<?php

/**
 * FhirAppointmentService handles the mapping of data from the OpenEMR appointment service into FHIR resources.
 * @package openemr
 * @link      http://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointment;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLocation;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPatient;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPractitioner;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAddress;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAppointmentStatus;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCoding;
use OpenEMR\FHIR\R4\FHIRElement\FHIRContactPoint;
use OpenEMR\FHIR\R4\FHIRElement\FHIRHumanName;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIdentifier;
use OpenEMR\FHIR\R4\FHIRElement\FHIRInstant;
use OpenEMR\FHIR\R4\FHIRElement\FHIRExtension;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRParticipationStatus;
use OpenEMR\FHIR\R4\FHIRResource\FHIRAppointment\FHIRAppointmentParticipant;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\AppointmentService;
use OpenEMR\Services\FHIR\Traits\BulkExportSupportAllOperationsTrait;
use OpenEMR\Services\FHIR\Traits\FhirBulkExportDomainResourceTrait;
use OpenEMR\Services\FHIR\Traits\PatientSearchTrait;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;

class FhirAppointmentService extends FhirServiceBase implements IPatientCompartmentResourceService, IFhirExportableResourceService
{
    use BulkExportSupportAllOperationsTrait;
    use FhirBulkExportDomainResourceTrait;
    use PatientSearchTrait;

    const APPOINTMENT_TYPE_LOCATION = "LOC";
    const APPOINTMENT_TYPE_LOCATION_TEXT = "Location";
    const PARTICIPANT_TYPE_LOCATION = "LOC";
    const PARTICIPANT_TYPE_LOCATION_TEXT = "Location";
    const PARTICIPANT_TYPE_PARTICIPANT = "PART";
    const PARTICIPANT_TYPE_PRIMARY_PERFORMER = "PPRF";
    const PARTICIPANT_TYPE_PRIMARY_PERFORMER_TEXT = "Primary Performer";
    const PARTICIPANT_TYPE_PARTICIPANT_TEXT = "Participant";

    /**
     * @var AppointmentService
     */
    private $appointmentService;

    public function __construct($fhirApiURL = null)
    {
        parent::__construct($fhirApiURL);
        $this->appointmentService = new AppointmentService();
    }

    /**
     * Returns an array mapping FHIR Resource search parameters to OpenEMR search parameters
     */
    protected function loadSearchParameters()
    {
        return  [
            'patient' => $this->getPatientContextSearchField(),
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('pc_uuid', ServiceField::TYPE_UUID)]),
            'date' => new FhirSearchParameterDefinition('date', SearchFieldType::DATE, ['pc_eventDate']),
            'location' => new FhirSearchParameterDefinition('location', SearchFieldType::REFERENCE, [new ServiceField('f1_map.uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => $this->getLastModifiedSearchField(),
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['pc_time']);
    }

    /**
     * Parses an OpenEMR data record, returning the equivalent FHIR Resource
     *
     * @param $dataRecord The source OpenEMR data record
     * @param $encode Indicates if the returned resource is encoded into a string. Defaults to True.
     * @return the FHIR Resource. Returned format is defined using $encode parameter.
     */
    public function parseOpenEMRRecord($dataRecord = array(), $encode = false)
    {
        $appt = new FHIRAppointment();

        $fhirMeta = new FHIRMeta();
        $fhirMeta->setVersionId("1");
        $fhirMeta->setLastUpdated(UtilsService::getLocalDateAsUTC($dataRecord['pc_time']));
        $appt->setMeta($fhirMeta);

        $id = new FHIRId();
        $id->setValue($dataRecord['pc_uuid']);
        $appt->setId($id);

        // now we need to parse out our status
        $statusCode = 'pending'; // there can be a lot of different status and we will default to pending
        switch ($dataRecord['pc_apptstatus']) {
            case '-': // none
                // None of the participant(s) have finalized their acceptance of the appointment request, and the start/end time might not be set yet.
                $statusCode = 'proposed';
                break;

            case '#': // insurance / financial issue
            case '^': // pending
                // Some or all of the participant(s) have not finalized their acceptance of the appointment request.
                $statusCode = 'pending';
                break;
            case '>': // checked out
            case '$': // coding done
                $statusCode = 'fulfilled';
                break;
            case 'AVM': // AVM confirmed
            case 'SMS': // SMS confirmed
            case 'EMAIL': // Email confirmed
            case '*': // reminder done
                // All participant(s) have been considered and the appointment is confirmed to go ahead at the date/times specified.
                $statusCode = 'booked';
                break;
            case '%': // Cancelled < 24h
            case '!': // left w/o visit
            case 'x':
                // The appointment has been cancelled.
                $statusCode = 'cancelled';
                break;
            case '?':
                // Some or all of the participant(s) have not/did not appear for the appointment (usually the patient).
                $statusCode = 'noshow';
                break;
            case '~': // arrived late
            case '@':
                $statusCode = 'arrived';
                break;
            case '<': // in exam room
            case '+': // chart pulled
                // When checked in, all pre-encounter administrative work is complete, and the encounter may begin. (where multiple patients are involved, they are all present).
                $statusCode = 'checked-in';
                break;
            case 'CALL': // Callback requested
                $statusCode = 'waitlist';
                //  The appointment has been placed on a waitlist, to be scheduled/confirmed in the future when a slot/service is available. A specific time might or might not be pre-allocated.
                break;
        }
        // TODO: add an event here allowing people to update / configure the FHIR status
        $apptStatus = new FHIRAppointmentStatus();
        $apptStatus->setValue($statusCode);
        $appt->setStatus($apptStatus);

        // now add appointmentType coding
        if (!empty($dataRecord['pc_catid'])) {
            $category = $this->appointmentService->getOneCalendarCategory($dataRecord['pc_catid']);
            $appointmentType = new FHIRCodeableConcept();
            $code = new FHIRCoding();
            $code->setCode($category[ 0 ][ 'pc_constant_id' ]);
            $code->setDisplay($category[ 0 ][ 'pc_catname' ]);
            // var_dump( $_SERVER );
            $system = str_replace('/Appointment', '/ValueSet/appointment-type', $GLOBALS['site_addr_oath'] . ($_SERVER['REDIRECT_URL'] ?? ''));
            $code->setSystem($system);
            $appointmentType->addCoding($code);
            $appt->setAppointmentType($appointmentType);
        }


        // now parse out the participants
        // patient first
        if (!empty($dataRecord['puuid'])) {
            $patient = new FHIRAppointmentParticipant();
            $participantType = UtilsService::createCodeableConcept([
                self::PARTICIPANT_TYPE_PARTICIPANT =>
                    [
                        'code' => self::PARTICIPANT_TYPE_PARTICIPANT
                        ,'description' => self::PARTICIPANT_TYPE_PARTICIPANT_TEXT
                        ,'system' => FhirCodeSystemConstants::HL7_PARTICIPATION_TYPE
                    ]
            ]);
            $patient->addType($participantType);

            // Build display name for the patient actor reference
            $patientDisplayName = trim(($dataRecord['fname'] ?? '') . ' ' . ($dataRecord['lname'] ?? ''));
            $patientRef = UtilsService::createRelativeReference('Patient', $dataRecord['puuid']);
            if (!empty($patientDisplayName)) {
                $patientRef->setDisplay($patientDisplayName);
            }
            $patient->setActor($patientRef);

            $status = new FHIRParticipationStatus();
            $status->setValue('accepted'); // we don't really track any other field right now in FHIR
            $patient->setStatus($status);
            $appt->addParticipant($patient);

            // Add contained Patient resource with full demographics
            $containedPatient = new FHIRPatient();
            $containedPatientId = new FHIRId();
            $containedPatientId->setValue($dataRecord['puuid']);
            $containedPatient->setId($containedPatientId);

            // Name (given, middle, family)
            $humanName = new FHIRHumanName();
            if (!empty($dataRecord['lname'])) {
                $humanName->setFamily($dataRecord['lname']);
            }
            if (!empty($dataRecord['fname'])) {
                $humanName->addGiven($dataRecord['fname']);
            }
            if (!empty($dataRecord['mname'])) {
                $humanName->addGiven($dataRecord['mname']);
            }
            $containedPatient->addName($humanName);

            // Date of birth
            if (!empty($dataRecord['DOB'])) {
                $containedPatient->setBirthDate($dataRecord['DOB']);
            }

            // Gender
            if (!empty($dataRecord['sex'])) {
                $genderMap = ['Male' => 'male', 'Female' => 'female', 'Other' => 'other'];
                $containedPatient->setGender($genderMap[$dataRecord['sex']] ?? 'unknown');
            }

            // Telecom (phone, cell, email)
            if (!empty($dataRecord['phone_home'])) {
                $phoneHome = new FHIRContactPoint();
                $phoneHome->setSystem('phone');
                $phoneHome->setUse('home');
                $phoneHome->setValue($dataRecord['phone_home']);
                $containedPatient->addTelecom($phoneHome);
            }
            if (!empty($dataRecord['phone_cell'])) {
                $phoneCell = new FHIRContactPoint();
                $phoneCell->setSystem('phone');
                $phoneCell->setUse('mobile');
                $phoneCell->setValue($dataRecord['phone_cell']);
                $containedPatient->addTelecom($phoneCell);
            }
            if (!empty($dataRecord['patient_email'])) {
                $emailContact = new FHIRContactPoint();
                $emailContact->setSystem('email');
                $emailContact->setValue($dataRecord['patient_email']);
                $containedPatient->addTelecom($emailContact);
            }

            // Address
            if (!empty($dataRecord['patient_street']) || !empty($dataRecord['patient_city'])) {
                $patientAddress = new FHIRAddress();
                $patientAddress->setUse('home');
                if (!empty($dataRecord['patient_street'])) {
                    $patientAddress->addLine($dataRecord['patient_street']);
                }
                if (!empty($dataRecord['patient_city'])) {
                    $patientAddress->setCity($dataRecord['patient_city']);
                }
                if (!empty($dataRecord['patient_state'])) {
                    $patientAddress->setState($dataRecord['patient_state']);
                }
                if (!empty($dataRecord['patient_postal_code'])) {
                    $patientAddress->setPostalCode($dataRecord['patient_postal_code']);
                }
                if (!empty($dataRecord['patient_country_code'])) {
                    $patientAddress->setCountry($dataRecord['patient_country_code']);
                }
                $containedPatient->addAddress($patientAddress);
            }

            $appt->addContained($containedPatient);
        }

        // now provider
        if (!empty($dataRecord['pce_aid_uuid'])) {
            $provider = new FHIRAppointmentParticipant();
            $providerType = UtilsService::createCodeableConcept([
                self::PARTICIPANT_TYPE_PRIMARY_PERFORMER =>
                    [
                        'code' => self::PARTICIPANT_TYPE_PRIMARY_PERFORMER
                        ,'description' => self::PARTICIPANT_TYPE_PRIMARY_PERFORMER_TEXT
                        ,'system' => FhirCodeSystemConstants::HL7_PARTICIPATION_TYPE
                    ]
            ]);
            $provider->addType($providerType);

            // Build display name for the provider actor reference
            $providerDisplayName = trim(($dataRecord['provider_fname'] ?? '') . ' ' . ($dataRecord['provider_lname'] ?? ''));

            // we can only provide the provider if they have an NPI, otherwise they are a person
            if (!empty($dataRecord['pce_aid_npi'])) {
                $providerRef = UtilsService::createRelativeReference('Practitioner', $dataRecord['pce_aid_uuid']);
                if (!empty($providerDisplayName)) {
                    $providerRef->setDisplay($providerDisplayName);
                }
                $provider->setActor($providerRef);
            } else {
                $providerRef = UtilsService::createRelativeReference('Person', $dataRecord['pce_aid_uuid']);
                if (!empty($providerDisplayName)) {
                    $providerRef->setDisplay($providerDisplayName);
                }
                $provider->setActor($providerRef);
            }
            $status = new FHIRParticipationStatus();
            $status->setValue('accepted'); // we don't really track any other field right now in FHIR
            $provider->setStatus($status);
            $appt->addParticipant($provider);

            // Add contained Practitioner resource with full details
            $containedPractitioner = new FHIRPractitioner();
            $containedPractitionerId = new FHIRId();
            $containedPractitionerId->setValue($dataRecord['pce_aid_uuid']);
            $containedPractitioner->setId($containedPractitionerId);

            // Name (given, middle, family)
            $practitionerName = new FHIRHumanName();
            if (!empty($dataRecord['provider_lname'])) {
                $practitionerName->setFamily($dataRecord['provider_lname']);
            }
            if (!empty($dataRecord['provider_fname'])) {
                $practitionerName->addGiven($dataRecord['provider_fname']);
            }
            if (!empty($dataRecord['provider_mname'])) {
                $practitionerName->addGiven($dataRecord['provider_mname']);
            }
            $containedPractitioner->addName($practitionerName);

            // NPI identifier
            if (!empty($dataRecord['pce_aid_npi'])) {
                $npiIdentifier = new FHIRIdentifier();
                $npiIdentifier->setSystem('http://hl7.org/fhir/sid/us-npi');
                $npiIdentifier->setValue($dataRecord['pce_aid_npi']);
                $containedPractitioner->addIdentifier($npiIdentifier);
            }

            // Taxonomy identifier
            if (!empty($dataRecord['provider_taxonomy'])) {
                $taxonomyIdentifier = new FHIRIdentifier();
                $taxonomyIdentifier->setSystem('http://nucc.org/provider-taxonomy');
                $taxonomyIdentifier->setValue($dataRecord['provider_taxonomy']);
                $containedPractitioner->addIdentifier($taxonomyIdentifier);
            }

            // Specialty as qualification
            if (!empty($dataRecord['provider_specialty'])) {
                $qualificationCode = new FHIRCodeableConcept();
                $specialtyCoding = new FHIRCoding();
                $specialtyCoding->setDisplay($dataRecord['provider_specialty']);
                $qualificationCode->addCoding($specialtyCoding);
                $containedPractitioner->addQualification(['code' => $qualificationCode]);
            }

            // Telecom (phone, cell, email)
            if (!empty($dataRecord['provider_phone'])) {
                $provPhone = new FHIRContactPoint();
                $provPhone->setSystem('phone');
                $provPhone->setUse('work');
                $provPhone->setValue($dataRecord['provider_phone']);
                $containedPractitioner->addTelecom($provPhone);
            }
            if (!empty($dataRecord['provider_phonecell'])) {
                $provCell = new FHIRContactPoint();
                $provCell->setSystem('phone');
                $provCell->setUse('mobile');
                $provCell->setValue($dataRecord['provider_phonecell']);
                $containedPractitioner->addTelecom($provCell);
            }
            if (!empty($dataRecord['provider_email'])) {
                $provEmail = new FHIRContactPoint();
                $provEmail->setSystem('email');
                $provEmail->setValue($dataRecord['provider_email']);
                $containedPractitioner->addTelecom($provEmail);
            }

            // Address
            if (!empty($dataRecord['provider_street']) || !empty($dataRecord['provider_city'])) {
                $provAddress = new FHIRAddress();
                $provAddress->setUse('work');
                if (!empty($dataRecord['provider_street'])) {
                    $provAddress->addLine($dataRecord['provider_street']);
                }
                if (!empty($dataRecord['provider_city'])) {
                    $provAddress->setCity($dataRecord['provider_city']);
                }
                if (!empty($dataRecord['provider_state'])) {
                    $provAddress->setState($dataRecord['provider_state']);
                }
                if (!empty($dataRecord['provider_zip'])) {
                    $provAddress->setPostalCode($dataRecord['provider_zip']);
                }
                $provAddress->setCountry('US');
                $containedPractitioner->addAddress($provAddress);
            }

            $appt->addContained($containedPractitioner);
        }

        // now location
        if (!empty($dataRecord['facility_uuid'])) {
            $location = new FHIRAppointmentParticipant();
            $participantType = UtilsService::createCodeableConcept([
                self::PARTICIPANT_TYPE_LOCATION =>
                    [
                        'code' => self::PARTICIPANT_TYPE_LOCATION
                        ,'description' => self::PARTICIPANT_TYPE_LOCATION_TEXT
                        ,'system' => FhirCodeSystemConstants::HL7_PARTICIPATION_TYPE
                    ]
            ]);
            $location->addType($participantType);

            $locationRef = UtilsService::createRelativeReference('Location', $dataRecord['facility_uuid']);
            if (!empty($dataRecord['facility_name'])) {
                $locationRef->setDisplay($dataRecord['facility_name']);
            }
            $location->setActor($locationRef);

            $status = new FHIRParticipationStatus();
            $status->setValue('accepted'); // we don't really track any other field right now in FHIR
            $location->setStatus($status);
            $appt->addParticipant($location);

            // Add contained Location resource with name, address, phone
            $containedLocation = new FHIRLocation();
            $containedLocationId = new FHIRId();
            $containedLocationId->setValue($dataRecord['facility_uuid']);
            $containedLocation->setId($containedLocationId);

            if (!empty($dataRecord['facility_name'])) {
                $containedLocation->setName($dataRecord['facility_name']);
            }

            // Add facility address
            if (!empty($dataRecord['facility_street']) || !empty($dataRecord['facility_city'])) {
                $address = new FHIRAddress();
                if (!empty($dataRecord['facility_street'])) {
                    $address->addLine($dataRecord['facility_street']);
                }
                if (!empty($dataRecord['facility_city'])) {
                    $address->setCity($dataRecord['facility_city']);
                }
                if (!empty($dataRecord['facility_state'])) {
                    $address->setState($dataRecord['facility_state']);
                }
                if (!empty($dataRecord['facility_postal_code'])) {
                    $address->setPostalCode($dataRecord['facility_postal_code']);
                }
                if (!empty($dataRecord['facility_country_code'])) {
                    $address->setCountry($dataRecord['facility_country_code']);
                }
                $containedLocation->setAddress($address);
            }

            if (!empty($dataRecord['facility_phone'])) {
                $phone = new FHIRContactPoint();
                $phone->setSystem('phone');
                $phone->setValue($dataRecord['facility_phone']);
                $containedLocation->addTelecom($phone);
            }

            $appt->addContained($containedLocation);
        }

        // now let's get start and end dates

        // start time
        if (!empty($dataRecord['pc_eventDate'])) {
            $concatenatedDate = $dataRecord['pc_eventDate'] . ' ' . $dataRecord['pc_startTime'];
            $startInstant = UtilsService::getLocalDateAsUTC($concatenatedDate);
            $appt->setStart(new FHIRInstant($startInstant));
        } elseif ($dataRecord['pc_endDate'] != '0000-00-00' && !empty($dataRecord['pc_startTime'])) {
            $concatenatedDate = $dataRecord['pc_endDate'] . ' ' . $dataRecord['pc_startTime'];
            $startInstant = UtilsService::getLocalDateAsUTC($concatenatedDate);
            $appt->setStart(new FHIRInstant($startInstant));
        }

        // if we have a start date and and end time we will use that
        if (!empty($dataRecord['pc_eventDate']) && !empty($dataRecord['pc_endTime'])) {
            $concatenatedDate = $dataRecord['pc_eventDate'] . ' ' . $dataRecord['pc_endTime'];
            $endInstant = UtilsService::getLocalDateAsUTC($concatenatedDate);
            $appt->setEnd(new FHIRInstant($endInstant));
        } elseif (!empty($dataRecord['pc_endDate']) && !empty($dataRecord['pc_endTime'])) {
            $concatenatedDate = $dataRecord['pc_endDate'] . ' ' . $dataRecord['pc_endTime'];
            $endInstant = UtilsService::getLocalDateAsUTC($concatenatedDate);
            $appt->setEnd(new FHIRInstant($endInstant));
        }

        if (!empty($dataRecord['pc_hometext'])) {
            $appt->setComment($dataRecord['pc_hometext']);
        }

        // Emit case_id as FHIR extension
        if (!empty($dataRecord['case_id'])) {
            $caseExt = new FHIRExtension();
            $caseExt->setUrl('urn:echelon:case-id');
            $caseExt->setValueString($dataRecord['case_id']);
            $appt->addExtension($caseExt);
        }

        return $appt;
    }


    /**
     * Searches for OpenEMR records using OpenEMR search parameters
     * @param openEMRSearchParameters OpenEMR search fields
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return OpenEMR records
     */
    protected function searchForOpenEMRRecords($openEMRSearchParameters, $puuidBind = null): ProcessingResult
    {
        return $this->appointmentService->search($openEMRSearchParameters, true, $puuidBind);
    }

    /**
     * Parses a FHIR Appointment Resource, returning the equivalent OpenEMR appointment record.
     *
     * @param  FHIRDomainResource $fhirResource The source FHIR resource
     * @return array a mapped OpenEMR data record (array)
     */
    public function parseFhirResource(FHIRDomainResource $fhirResource)
    {
        if (!$fhirResource instanceof FHIRAppointment) {
            throw new \BadMethodCallException("fhir resource must be of type " . FHIRAppointment::class);
        }

        $data = array();

        // Map FHIR status → OpenEMR pc_apptstatus
        $status = $fhirResource->getStatus();
        $statusStr = is_object($status) ? (string)$status : ($status ?? '');
        if (!empty($statusStr)) {
            $data['pc_apptstatus'] = $this->mapFhirStatusToOpenEmr($statusStr);
        }

        // Map appointmentType → pc_catid and pc_title
        // Handle both FHIRCodeableConcept object and raw array forms
        $appointmentType = $fhirResource->getAppointmentType();
        if (!empty($appointmentType)) {
            $codings = is_array($appointmentType)
                ? ($appointmentType['coding'] ?? [])
                : (method_exists($appointmentType, 'getCoding') ? $appointmentType->getCoding() : []);
            if (!empty($codings)) {
                $coding = $codings[0];
                $constantId = is_array($coding) ? ($coding['code'] ?? '') : (string)$coding->getCode();
                if (!empty($constantId)) {
                    $catId = $this->resolveCalendarCategoryFromConstantId($constantId);
                    if ($catId !== null) {
                        $data['pc_catid'] = $catId;
                    }
                }
                $display = is_array($coding) ? ($coding['display'] ?? '') : (string)$coding->getDisplay();
                if (!empty($display)) {
                    $data['pc_title'] = $display;
                }
            }
        }

        // Map start → pc_eventDate + pc_startTime
        $start = $fhirResource->getStart();
        $startValue = is_object($start) ? (string)$start : ($start ?? '');
        if (!empty($startValue)) {
            $startDateTime = new \DateTime($startValue);
            $startDateTime->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            $data['pc_eventDate'] = $startDateTime->format('Y-m-d');
            $data['pc_startTime'] = $startDateTime->format('H:i');
        }

        // Map duration (minutesDuration or calculate from start/end)
        $minutesDuration = $fhirResource->getMinutesDuration();
        $durationVal = is_object($minutesDuration) ? (int)(string)$minutesDuration : ($minutesDuration ?? 0);
        $end = $fhirResource->getEnd();
        $endValue = is_object($end) ? (string)$end : ($end ?? '');
        if (!empty($durationVal)) {
            $data['pc_duration'] = (int)$durationVal * 60;
        } elseif (!empty($startValue) && !empty($endValue)) {
            $endDateTime = new \DateTime($endValue);
            $startDT = new \DateTime($startValue);
            $diff = $startDT->diff($endDateTime);
            $data['pc_duration'] = ($diff->h * 3600) + ($diff->i * 60) + $diff->s;
        }

        // Map comment → pc_hometext
        $comment = $fhirResource->getComment();
        $commentStr = is_object($comment) ? (string)$comment : ($comment ?? '');
        if (!empty($commentStr)) {
            $data['pc_hometext'] = $commentStr;
        }

        // Parse participants (Patient → pid, Practitioner → pc_aid, Location → pc_facility)
        // Handle both FHIRAppointmentParticipant objects and raw array forms
        $participants = $fhirResource->getParticipant();
        if (!empty($participants)) {
            foreach ($participants as $participant) {
                // Extract reference string from either object or array form
                if (is_array($participant)) {
                    $actor = $participant['actor'] ?? null;
                    $reference = is_array($actor) ? ($actor['reference'] ?? '') : '';
                } else {
                    $actor = $participant->getActor();
                    if (empty($actor)) {
                        continue;
                    }
                    $reference = (string)$actor->getReference();
                }
                if (empty($reference)) {
                    continue;
                }

                $parts = explode('/', $reference);
                if (count($parts) < 2) {
                    continue;
                }
                // Handle full URLs like "Patient/uuid" or "http://host/fhir/Patient/uuid"
                $resourceType = $parts[count($parts) - 2];
                $uuid = $parts[count($parts) - 1];

                switch ($resourceType) {
                    case 'Patient':
                        $pid = $this->resolvePatientUuidToPid($uuid);
                        if ($pid !== null) {
                            $data['pid'] = $pid;
                        }
                        break;
                    case 'Practitioner':
                    case 'Person':
                        $providerId = $this->resolvePractitionerUuidToId($uuid);
                        if ($providerId !== null) {
                            $data['pc_aid'] = $providerId;
                        }
                        break;
                    case 'Location':
                        $facilityId = $this->resolveLocationUuidToFacilityId($uuid);
                        if ($facilityId !== null) {
                            $data['pc_facility'] = $facilityId;
                            if (!isset($data['pc_billing_location'])) {
                                $data['pc_billing_location'] = $facilityId;
                            }
                        }
                        break;
                }
            }
        }

        // Extract case_id from FHIR extensions
        $extensions = $fhirResource->getExtension();
        if (!empty($extensions)) {
            foreach ($extensions as $ext) {
                $extUrl = (string)$ext->getUrl();
                if ($extUrl === 'urn:echelon:case-id') {
                    $val = $ext->getValueString();
                    if (!empty($val)) {
                        $data['case_id'] = (string)$val;
                    }
                    break;
                }
            }
        }

        return $data;
    }

    /**
     * Inserts an OpenEMR record into the system.
     *
     * @param  array $openEmrRecord OpenEMR appointment record
     * @return ProcessingResult
     */
    public function insertOpenEMRRecord($openEmrRecord)
    {
        $processingResult = new ProcessingResult();

        if (empty($openEmrRecord['pid'])) {
            $processingResult->setValidationMessages(["participant" => "A Patient participant is required"]);
            return $processingResult;
        }

        // Set defaults for required fields that may not have been provided
        if (empty($openEmrRecord['pc_catid'])) {
            $openEmrRecord['pc_catid'] = 5; // Office Visit
        }
        if (empty($openEmrRecord['pc_title'])) {
            $openEmrRecord['pc_title'] = 'Office Visit';
        }
        if (empty($openEmrRecord['pc_apptstatus'])) {
            $openEmrRecord['pc_apptstatus'] = '-';
        }
        if (!isset($openEmrRecord['pc_duration']) || $openEmrRecord['pc_duration'] === 0) {
            $openEmrRecord['pc_duration'] = 900; // 15 minutes
        }
        if (empty($openEmrRecord['pc_hometext'])) {
            $openEmrRecord['pc_hometext'] = '';
        }
        if (empty($openEmrRecord['pc_facility'])) {
            // Default to the first active facility
            $defaultFacility = QueryUtils::fetchSingleValue("SELECT id FROM facility ORDER BY id LIMIT 1", 'id', []);
            $openEmrRecord['pc_facility'] = $defaultFacility ?? 0;
        }
        if (empty($openEmrRecord['pc_billing_location'])) {
            $openEmrRecord['pc_billing_location'] = $openEmrRecord['pc_facility'];
        }

        $pid = $openEmrRecord['pid'];
        $eid = $this->appointmentService->insert($pid, $openEmrRecord);

        if ($eid) {
            // Persist case_id if provided
            if (!empty($openEmrRecord['case_id'])) {
                sqlStatement(
                    "UPDATE `openemr_postcalendar_events` SET `case_id` = ? WHERE `pc_eid` = ?",
                    [$openEmrRecord['case_id'], $eid]
                );
            }

            $records = $this->appointmentService->getAppointment($eid);
            if (!empty($records)) {
                // Convert raw OpenEMR record to FHIR Appointment
                $fhirRecord = $this->parseOpenEMRRecord($records[0]);
                $processingResult->addData($fhirRecord);
            }
        } else {
            $processingResult->setValidationMessages(["insert" => "Failed to insert appointment"]);
        }

        return $processingResult;
    }

    /**
     * Updates an existing OpenEMR record.
     *
     * @param  string $fhirResourceId The OpenEMR record's FHIR Resource ID (UUID).
     * @param  array  $updatedOpenEMRRecord The "updated" OpenEMR record.
     * @return ProcessingResult
     */
    public function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord)
    {
        $processingResult = new ProcessingResult();

        $eid = $this->appointmentService->getAppointmentByUuid($fhirResourceId);
        if (empty($eid)) {
            $processingResult->setValidationMessages(["uuid" => "Appointment not found for UUID " . $fhirResourceId]);
            return $processingResult;
        }

        // Fetch existing appointment to fill in required fields not provided in the update payload
        $existingRecords = $this->appointmentService->getAppointment($eid);
        if (!empty($existingRecords)) {
            $existing = $existingRecords[0];
            // Set defaults from existing record for required fields the validator expects
            if (empty($updatedOpenEMRRecord['pc_hometext'])) {
                $updatedOpenEMRRecord['pc_hometext'] = !empty($existing['pc_hometext']) ? $existing['pc_hometext'] : ' ';
            }
            if (empty($updatedOpenEMRRecord['pc_facility'])) {
                $updatedOpenEMRRecord['pc_facility'] = $existing['pc_facility'] ?? 0;
            }
            if (empty($updatedOpenEMRRecord['pc_billing_location'])) {
                $updatedOpenEMRRecord['pc_billing_location'] = $existing['pc_billing_location'] ?? 0;
            }
            if (empty($updatedOpenEMRRecord['pc_catid'])) {
                $updatedOpenEMRRecord['pc_catid'] = $existing['pc_catid'] ?? 5;
            }
            if (empty($updatedOpenEMRRecord['pc_title'])) {
                $updatedOpenEMRRecord['pc_title'] = $existing['pc_title'] ?? 'Office Visit';
            }
            if (empty($updatedOpenEMRRecord['pc_duration'])) {
                $updatedOpenEMRRecord['pc_duration'] = $existing['pc_duration'] ?? 900;
            }
            if (empty($updatedOpenEMRRecord['pc_apptstatus'])) {
                $updatedOpenEMRRecord['pc_apptstatus'] = $existing['pc_apptstatus'] ?? '-';
            }
            if (empty($updatedOpenEMRRecord['pid'])) {
                $updatedOpenEMRRecord['pid'] = $existing['pid'] ?? 0;
            }
            if (empty($updatedOpenEMRRecord['pc_aid'])) {
                $updatedOpenEMRRecord['pc_aid'] = $existing['pc_aid'] ?? 0;
            }
            if (empty($updatedOpenEMRRecord['pc_eventDate'])) {
                $updatedOpenEMRRecord['pc_eventDate'] = $existing['pc_eventDate'] ?? '';
            }
            if (empty($updatedOpenEMRRecord['pc_startTime'])) {
                // DB stores HH:MM:SS but validator expects HH:MM (5 chars)
                $existingStart = $existing['pc_startTime'] ?? '';
                $updatedOpenEMRRecord['pc_startTime'] = substr($existingStart, 0, 5);
            }
        }

        return $this->appointmentService->update($eid, $updatedOpenEMRRecord);
    }

    /**
     * Maps a FHIR Appointment status to an OpenEMR pc_apptstatus code.
     */
    private function mapFhirStatusToOpenEmr($fhirStatus)
    {
        $map = [
            'proposed'   => '-',
            'pending'    => '^',
            'fulfilled'  => '>',
            'booked'     => '*',
            'cancelled'  => 'x',
            'noshow'     => '?',
            'arrived'    => '@',
            'checked-in' => '<',
            'waitlist'   => 'CALL',
        ];
        return $map[$fhirStatus] ?? '-';
    }

    /**
     * Resolves a Patient FHIR UUID to an OpenEMR pid.
     */
    private function resolvePatientUuidToPid($uuid)
    {
        $uuidBinary = UuidRegistry::uuidToBytes($uuid);
        if ($uuidBinary === false) {
            return null;
        }
        return QueryUtils::fetchSingleValue(
            "SELECT pid FROM patient_data WHERE uuid = ?",
            'pid',
            [$uuidBinary]
        );
    }

    /**
     * Resolves a Practitioner FHIR UUID to an OpenEMR users.id.
     */
    private function resolvePractitionerUuidToId($uuid)
    {
        $uuidBinary = UuidRegistry::uuidToBytes($uuid);
        if ($uuidBinary === false) {
            return null;
        }
        return QueryUtils::fetchSingleValue(
            "SELECT id FROM users WHERE uuid = ?",
            'id',
            [$uuidBinary]
        );
    }

    /**
     * Resolves a Location FHIR UUID to an OpenEMR facility.id.
     */
    private function resolveLocationUuidToFacilityId($uuid)
    {
        $uuidBinary = UuidRegistry::uuidToBytes($uuid);
        if ($uuidBinary === false) {
            return null;
        }
        return QueryUtils::fetchSingleValue(
            "SELECT id FROM facility WHERE uuid = ?",
            'id',
            [$uuidBinary]
        );
    }

    /**
     * Resolves a calendar category constant_id to a pc_catid.
     */
    private function resolveCalendarCategoryFromConstantId($constantId)
    {
        return QueryUtils::fetchSingleValue(
            "SELECT pc_catid FROM openemr_postcalendar_categories WHERE pc_constant_id = ?",
            'pc_catid',
            [$constantId]
        );
    }

    /**
     * Creates the Provenance resource  for the equivalent FHIR Resource
     *
     * @param $dataRecord The source OpenEMR data record
     * @param $encode Indicates if the returned resource is encoded into a string. Defaults to True.
     * @return the FHIR Resource. Returned format is defined using $encode parameter.
     */
    public function createProvenanceResource($dataRecord, $encode = false)
    {
        if (!($dataRecord instanceof FHIRAppointment)) {
            throw new \BadMethodCallException("Data record should be correct instance class");
        }
        $fhirProvenanceService = new FhirProvenanceService();
        // we don't have an individual authorship right now for appointments so we default to billing organization
        $fhirProvenance = $fhirProvenanceService->createProvenanceForDomainResource($dataRecord);
        if ($encode) {
            return json_encode($fhirProvenance);
        } else {
            return $fhirProvenance;
        }
    }
}
