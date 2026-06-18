<?php

/**
 * FhirPatientDocumentReferenceService.php
 * @package openemr
 * @link      http://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR\DocumentReference;

use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentReference;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRPatient;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAddress;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAttachment;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRContactPoint;
use OpenEMR\FHIR\R4\FHIRElement\FHIRExtension;
use OpenEMR\FHIR\R4\FHIRElement\FHIRHumanName;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRElement\FHIRIdentifier;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMeta;
use OpenEMR\FHIR\R4\FHIRElement\FHIRPeriod;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRElement\FHIRUnsignedInt;
use OpenEMR\FHIR\R4\FHIRElement\FHIRUrl;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDocumentReference\FHIRDocumentReferenceContent;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDocumentReference\FHIRDocumentReferenceContext;
use OpenEMR\Services\DocumentService;
use OpenEMR\Services\FHIR\FhirCodeSystemConstants;
use OpenEMR\Services\FHIR\FhirOrganizationService;
use OpenEMR\Services\FHIR\FhirProvenanceService;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\Traits\FhirServiceBaseEmptyTrait;
use OpenEMR\Services\FHIR\Traits\PatientSearchTrait;
use OpenEMR\Services\FHIR\UtilsService;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Validators\ProcessingResult;

class FhirPatientDocumentReferenceService extends FhirServiceBase
{
    use FhirServiceBaseEmptyTrait;
    use PatientSearchTrait;

    /**
     * @var DocumentService
     */
    private $service;

    public function __construct($fhirApiURL = null)
    {
        parent::__construct($fhirApiURL);
        $this->service = new DocumentService();
    }


    public function supportsCategory($category)
    {
        // we have no category definitions right now for patient
        return false;
    }


    public function supportsCode($code)
    {
        // we don't support searching by code
        return false;
    }

    protected function loadSearchParameters()
    {
        return  [
            'patient' => $this->getPatientContextSearchField(),
            'category' => new FhirSearchParameterDefinition('category', SearchFieldType::TOKEN, ['category_name']),
            'date' => new FhirSearchParameterDefinition('date', SearchFieldType::DATETIME, ['date']),
            '_id' => new FhirSearchParameterDefinition('_id', SearchFieldType::TOKEN, [new ServiceField('uuid', ServiceField::TYPE_UUID)]),
            '_lastUpdated' => $this->getLastModifiedSearchField(),
        ];
    }

    public function getLastModifiedSearchField(): ?FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('_lastUpdated', SearchFieldType::DATETIME, ['date']);
    }

    /**
     * Maps a FHIR DocumentReference resource to an OpenEMR record array.
     * @param FHIRDocumentReference $fhirResource
     * @return array OpenEMR record
     */
    public function parseFhirResource($fhirResource = array())
    {
        $data = [];

        // Convert to array if it's a FHIR object, so we work uniformly with arrays
        // (FHIRDocumentReference constructor doesn't fully hydrate nested objects from arrays)
        if ($fhirResource instanceof FHIRDocumentReference) {
            $rawData = json_decode(json_encode($fhirResource), true);
        } elseif (is_array($fhirResource)) {
            $rawData = $fhirResource;
        } else {
            $rawData = (array)$fhirResource;
        }

        // Extract patient ID from subject.reference
        $subjectRef = $rawData['subject']['reference'] ?? null;
        if (!empty($subjectRef)) {
            $patientUuid = str_replace('Patient/', '', (string)$subjectRef);
            $pid = $this->resolvePatientUuidToPid($patientUuid);
            if ($pid) {
                $data['patient_id'] = $pid;
            }
        }

        // Extract file content from content[0].attachment
        $attachment = $rawData['content'][0]['attachment'] ?? null;
        if (!empty($attachment)) {
            $b64Data = $attachment['data'] ?? null;
            if (!empty($b64Data)) {
                $data['file_data'] = base64_decode((string)$b64Data);
            }
            $contentType = $attachment['contentType'] ?? null;
            if (!empty($contentType)) {
                $data['mimetype'] = (string)$contentType;
            }
            $title = $attachment['title'] ?? null;
            if (!empty($title)) {
                $data['filename'] = (string)$title;
            }
        }

        // Extract category from category[0].text
        $categoryText = $rawData['category'][0]['text'] ?? null;
        if (!empty($categoryText)) {
            $categoryId = $this->resolveCategoryNameToId((string)$categoryText);
            if ($categoryId) {
                $data['category_id'] = $categoryId;
            }
        }

        // Extract relatesTo for supersede workflow
        // relatesTo[0].code = "replaces", relatesTo[0].target.reference = "DocumentReference/{uuid}"
        $relatesTo = $rawData['relatesTo'][0] ?? null;
        if (!empty($relatesTo)) {
            $relCode = $relatesTo['code'] ?? null;
            $relTarget = $relatesTo['target']['reference'] ?? null;
            if ($relCode === 'replaces' && !empty($relTarget)) {
                $data['replaces_uuid'] = str_replace('DocumentReference/', '', (string)$relTarget);
            }
        }

        // Extract partner_id and case_id from FHIR extensions
        if (!empty($rawData['extension']) && is_array($rawData['extension'])) {
            foreach ($rawData['extension'] as $ext) {
                $extUrl = $ext['url'] ?? '';
                $extValue = $ext['valueString'] ?? '';
                if ($extUrl === 'urn:echelon:partner-id' && !empty($extValue)) {
                    $data['partner_id'] = (string)$extValue;
                } elseif ($extUrl === 'urn:echelon:case-id' && !empty($extValue)) {
                    $data['case_id'] = (string)$extValue;
                }
            }
        }

        // Default category: Medical Record (id=3) if none specified
        if (empty($data['category_id'])) {
            $data['category_id'] = 3;
        }

        // Default mimetype
        if (empty($data['mimetype'])) {
            $data['mimetype'] = 'application/octet-stream';
        }

        // Default filename
        if (empty($data['filename'])) {
            $data['filename'] = 'document_' . date('Y-m-d_His');
        }

        return $data;
    }

    /**
     * Creates a new document in OpenEMR from the parsed FHIR data.
     * @param array $openEmrRecord The parsed record from parseFhirResource
     * @return ProcessingResult
     */
    public function insertOpenEMRRecord($openEmrRecord)
    {
        $processingResult = new ProcessingResult();

        if (empty($openEmrRecord['patient_id'])) {
            $processingResult->setValidationMessages(['patient_id' => 'A valid patient reference (subject) is required']);
            return $processingResult;
        }

        if (empty($openEmrRecord['file_data'])) {
            $processingResult->setValidationMessages(['file_data' => 'File content (content[0].attachment.data) is required']);
            return $processingResult;
        }

        try {
            $pid = $openEmrRecord['patient_id'];
            $categoryId = $openEmrRecord['category_id'];
            $filename = $openEmrRecord['filename'];
            $mimetype = $openEmrRecord['mimetype'];
            $fileData = $openEmrRecord['file_data'];

            $doc = new \Document();
            $result = $doc->createDocument(
                $pid,
                $categoryId,
                $filename,
                $mimetype,
                $fileData
            );

            if (!empty($result)) {
                // createDocument returns error message string on failure, empty on success
                $processingResult->addInternalError('Failed to create document: ' . $result);
                return $processingResult;
            }

            // Persist partner_id and case_id if provided
            if (!empty($openEmrRecord['partner_id']) || !empty($openEmrRecord['case_id'])) {
                $docId = $doc->get_id();
                $setClauses = [];
                $bindValues = [];
                if (!empty($openEmrRecord['partner_id'])) {
                    $setClauses[] = "`partner_id` = ?";
                    $bindValues[] = $openEmrRecord['partner_id'];
                }
                if (!empty($openEmrRecord['case_id'])) {
                    $setClauses[] = "`case_id` = ?";
                    $bindValues[] = $openEmrRecord['case_id'];
                }
                $bindValues[] = $docId;
                sqlStatement(
                    "UPDATE `documents` SET " . implode(', ', $setClauses) . " WHERE `id` = ?",
                    $bindValues
                );
            }

            // If this replaces an existing document, mark the old one as superseded
            if (!empty($openEmrRecord['replaces_uuid'])) {
                $oldDoc = \Document::getDocumentForUuid($openEmrRecord['replaces_uuid']);
                if (!empty($oldDoc)) {
                    // Soft-delete marks as entered-in-error; we use deleted=2 for superseded
                    // But OpenEMR only has deleted 0/1, so we use process_deleted() which sets deleted=1
                    // The FHIR status will show as "entered-in-error" which is close enough to "superseded"
                    $oldDoc->process_deleted();
                }
            }

            // Get the UUID of the created document and fetch it back as FHIR
            $docUuid = $doc->get_uuid();
            if (!empty($docUuid)) {
                $uuidString = UuidRegistry::uuidToString($docUuid);
                $searchResult = $this->service->search([
                    'uuid' => new TokenSearchField('uuid', [new TokenSearchValue($uuidString, null, true)]),
                ]);
                if ($searchResult->hasData()) {
                    $records = $searchResult->getData();
                    $createdRecord = reset($records);
                    $fhirRecord = $this->parseOpenEMRRecord($createdRecord);
                    $processingResult->addData($fhirRecord);
                }
            }
        } catch (\Exception $e) {
            (new SystemLogger())->error(
                "FhirPatientDocumentReferenceService->insertOpenEMRRecord() exception",
                ['message' => $e->getMessage()]
            );
            $processingResult->addInternalError('Failed to create document: ' . $e->getMessage());
        }

        return $processingResult;
    }

    /**
     * Updates an existing document in OpenEMR.
     * - If file_data is present: replaces the actual file content using Document::replaceContent()
     * - If only metadata (filename/category): updates just the metadata
     * @param string $fhirResourceId The document UUID
     * @param array $updatedOpenEMRRecord The updated record data
     * @return ProcessingResult
     */
    public function updateOpenEMRRecord($fhirResourceId, $updatedOpenEMRRecord)
    {
        $processingResult = new ProcessingResult();

        try {
            $doc = \Document::getDocumentForUuid($fhirResourceId);
            if (empty($doc)) {
                $processingResult->setValidationMessages(['uuid' => 'Document not found for uuid: ' . $fhirResourceId]);
                return $processingResult;
            }

            // If new file content is provided, replace the actual file
            if (!empty($updatedOpenEMRRecord['file_data'])) {
                $filename = $updatedOpenEMRRecord['filename'] ?? $doc->get_name();
                $mimetype = $updatedOpenEMRRecord['mimetype'] ?? $doc->get_mimetype();
                $error = $doc->replaceContent($updatedOpenEMRRecord['file_data'], $filename, $mimetype);
                if (!empty($error)) {
                    $processingResult->addInternalError('Failed to replace document content: ' . $error);
                    return $processingResult;
                }
            } elseif (!empty($updatedOpenEMRRecord['filename'])) {
                // Update filename only (no new file content)
                $doc->set_name($updatedOpenEMRRecord['filename']);
                $doc->persist();
            }

            // Update category if provided
            if (!empty($updatedOpenEMRRecord['category_id'])) {
                $docId = $doc->get_id();
                sqlStatement(
                    "UPDATE categories_to_documents SET category_id = ? WHERE document_id = ?",
                    [$updatedOpenEMRRecord['category_id'], $docId]
                );
            }

            // Fetch the updated document and return it
            $searchResult = $this->service->search([
                'uuid' => new TokenSearchField('uuid', [new TokenSearchValue($fhirResourceId, null, true)]),
            ]);

            if ($searchResult->hasData()) {
                $records = $searchResult->getData();
                $processingResult->addData(reset($records));
            }
        } catch (\Exception $e) {
            (new SystemLogger())->error(
                "FhirPatientDocumentReferenceService->updateOpenEMRRecord() exception",
                ['message' => $e->getMessage()]
            );
            $processingResult->addInternalError('Failed to update document: ' . $e->getMessage());
        }

        return $processingResult;
    }

    /**
     * Resolves a Patient UUID to a PID (internal patient ID).
     * @param string $uuid The patient UUID
     * @return int|null The patient PID or null
     */
    private function resolvePatientUuidToPid($uuid)
    {
        try {
            $uuidBytes = UuidRegistry::uuidToBytes($uuid);
            $result = sqlQuery("SELECT pid FROM patient_data WHERE uuid = ?", [$uuidBytes]);
            if (!empty($result['pid'])) {
                return (int)$result['pid'];
            }
        } catch (\Exception $e) {
            (new SystemLogger())->error(
                "FhirPatientDocumentReferenceService->resolvePatientUuidToPid() failed",
                ['uuid' => $uuid, 'message' => $e->getMessage()]
            );
        }
        return null;
    }

    /**
     * Resolves a category name to a category ID.
     * @param string $name The category name
     * @return int|null The category ID or null
     */
    private function resolveCategoryNameToId($name)
    {
        // Try exact match first
        $result = sqlQuery("SELECT id FROM categories WHERE name = ?", [$name]);
        if (!empty($result['id'])) {
            return (int)$result['id'];
        }

        // Try case-insensitive match with underscores replaced by spaces
        $nameWithSpaces = str_replace('_', ' ', $name);
        $result = sqlQuery("SELECT id FROM categories WHERE LOWER(name) = LOWER(?)", [$nameWithSpaces]);
        if (!empty($result['id'])) {
            return (int)$result['id'];
        }

        return null;
    }

    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        if (isset($openEMRSearchParameters['category_name']) && $openEMRSearchParameters['category_name'] instanceof TokenSearchField) {
            // Convert underscores to spaces in category name (e.g. "Lab_Report" -> "Lab Report")
            $catField = $openEMRSearchParameters['category_name'];
            $newValues = [];
            foreach ($catField->getValues() as $tokenValue) {
                $code = $tokenValue->getCode();
                if (!empty($code)) {
                    $code = str_replace('_', ' ', $code);
                }
                $newValues[] = new TokenSearchValue($code, $tokenValue->getSystem(), false);
            }
            $openEMRSearchParameters['category_name'] = new TokenSearchField('category_name', $newValues);
        }
        if (isset($openEMRSearchParameters['patient'])) {
            // make sure that no other modifier such as NOT_EQUALS, OR missing=true is sent which would let system file names be
            // leaked out in the API
            $openEMRSearchParameters['patient']->setModifier(SearchModifier::EXACT);
        } else {
            // make sure we only return documents that are tied to patients
            $openEMRSearchParameters['patient'] = new TokenSearchField('puuid', [new TokenSearchValue(false, null)]);
            $openEMRSearchParameters['patient']->setModifier(SearchModifier::MISSING);
        }
        return $this->service->search($openEMRSearchParameters);
    }

    public function parseOpenEMRRecord($dataRecord = array(), $encode = false)
    {
        $docReference = new FHIRDocumentReference();
        $fhirMeta = new FHIRMeta();
        $fhirMeta->setVersionId('1');
        if (!empty($dataRecord['date'])) {
            $fhirMeta->setLastUpdated(UtilsService::getLocalDateAsUTC($dataRecord['date']));
        } else {
            $fhirMeta->setLastUpdated(UtilsService::getDateFormattedAsUTC());
        }
        $docReference->setMeta($fhirMeta);

        $id = new FHIRId();
        $id->setValue($dataRecord['uuid']);
        $docReference->setId($id);

        $identifier = new FHIRIdentifier();
        $identifier->setValue(new FHIRString($dataRecord['uuid']));
        $docReference->addIdentifier($identifier);

        // TODO: @adunsulag need to support content.attachment.url

        if (!empty($dataRecord['date'])) {
            $docReference->setDate(UtilsService::getLocalDateAsUTC($dataRecord['date']));
        } else {
            $docReference->setDate(UtilsService::createDataMissingExtension());
        }

        if (!empty($dataRecord['euuid'])) {
            $context = new FHIRDocumentReferenceContext();

            // we currently don't track anything dealing with start and end date for the context
            if (!empty($dataRecord['encounter_date'])) {
                $period = new FHIRPeriod();
                $period->setStart(UtilsService::getLocalDateAsUTC($dataRecord['encounter_date']));
                $context->setPeriod($period);
            }
            $context->addEncounter(UtilsService::createRelativeReference('Encounter', $dataRecord['euuid']));
            $docReference->setContext($context);
        }

        // populate the link to download the patient document
        if (!empty($dataRecord['uuid'])) {
            $url = $this->getFhirApiURL() . '/fhir/Binary/' . $dataRecord['uuid'];
            $content = new FHIRDocumentReferenceContent();
            $attachment = new FHIRAttachment();
            $attachment->setContentType($dataRecord['mimetype']);
            $attachment->setUrl(new FHIRUrl($url));
            $attachment->setTitle($dataRecord['name'] ?? '');
            if (!empty($dataRecord['size'])) {
                $attachment->setSize(new FHIRUnsignedInt($dataRecord['size']));
            }
            $content->setAttachment($attachment);
            // TODO: if we support tagging a specific document with a reference code we can put that here.
            // since it's plain text we have no other interpretation so we just use the mime type sufficient IHE Format code
            $contentCoding = UtilsService::createCoding(
                "urn:ihe:iti:xds:2017:mimeTypeSufficient",
                "mimeType Sufficient",
                FhirCodeSystemConstants::IHE_FORMATCODE_CODESYSTEM
            );
            $content->setFormat($contentCoding);
            $docReference->addContent($content);
        } else {
            // need to support data missing if its not there.
            $docReference->addContent(UtilsService::createDataMissingExtension());
        }

        if (!empty($dataRecord['puuid'])) {
            $patientDisplayName = trim(($dataRecord['fname'] ?? '') . ' ' . ($dataRecord['lname'] ?? ''));
            $patientRef = UtilsService::createRelativeReference('Patient', $dataRecord['puuid']);
            if (!empty($patientDisplayName)) {
                $patientRef->setDisplay($patientDisplayName);
            }
            $docReference->setSubject($patientRef);

            // Add contained Patient resource with full demographics
            $containedPatient = new FHIRPatient();
            $containedPatientId = new FHIRId();
            $containedPatientId->setValue($dataRecord['puuid']);
            $containedPatient->setId($containedPatientId);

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

            if (!empty($dataRecord['DOB'])) {
                $containedPatient->setBirthDate($dataRecord['DOB']);
            }
            if (!empty($dataRecord['sex'])) {
                $genderMap = ['Male' => 'male', 'Female' => 'female', 'Other' => 'other'];
                $containedPatient->setGender($genderMap[$dataRecord['sex']] ?? 'unknown');
            }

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

            $docReference->addContained($containedPatient);
        } else {
            $docReference->setSubject(UtilsService::createDataMissingExtension());
        }

        if (!empty($dataRecord['codes'])) {
            foreach ($dataRecord['codes'] as $code => $codeableConcept) {
                $docReference->addCategory(UtilsService::createCodeableConcept($codeableConcept));
            }
        } else {
            if (!empty($dataRecord['category_name'])) {
                $concept = new FHIRCodeableConcept();
                $concept->setText($dataRecord['category_name']);
                $docReference->addCategory($concept);
            } else {
                // although the category is extensible, ONC inferno fails to validate with an extended code set so we are
                // going to create data absent reasons.  The codes come from the document categories codes column.  If we are
                // missing the codes we will just go with a Data Absent Reason (DAR)
                $docReference->addCategory(UtilsService::createDataAbsentUnknownCodeableConcept());
            }
        }

        $fhirOrganizationService = new FhirOrganizationService();
        $orgReference = $fhirOrganizationService->getPrimaryBusinessEntityReference();
        $docReference->setCustodian($orgReference);

        // if we don't have a practitioner reference then it is the business owner that will be the author on
        // the clinical notes
        $authorReference = $orgReference;
        if (!empty($dataRecord['user_uuid'])) {
            if (!empty($dataRecord['user_npi'])) {
                $authorReference = UtilsService::createRelativeReference('Practitioner', $dataRecord['user_uuid']);
                $authorDisplayName = trim(($dataRecord['user_fname'] ?? '') . ' ' . ($dataRecord['user_lname'] ?? ''));
                if (!empty($authorDisplayName)) {
                    $authorReference->setDisplay($authorDisplayName);
                }
            }
        }

        if (!empty($authorReference)) {
            $docReference->addAuthor($authorReference);
        }

        if (!empty($dataRecord['deleted'])) {
            if ($dataRecord['deleted'] != 1) {
                $docReference->setStatus("current");
            } else {
                $docReference->setStatus("entered-in-error");
            }
        } else {
            $docReference->setStatus('current');
        }

        if (!empty($dataRecord['code'])) {
            $type = UtilsService::createCodeableConcept($dataRecord['code'], FhirCodeSystemConstants::LOINC, $dataRecord['codetext']);
            $docReference->setType($type);
        } else {
            $docReference->setType(UtilsService::createNullFlavorUnknownCodeableConcept());
        }

        // Emit partner_id and case_id as FHIR extensions
        if (!empty($dataRecord['partner_id'])) {
            $partnerExt = new FHIRExtension();
            $partnerExt->setUrl('urn:echelon:partner-id');
            $partnerExt->setValueString($dataRecord['partner_id']);
            $docReference->addExtension($partnerExt);
        }
        if (!empty($dataRecord['case_id'])) {
            $caseExt = new FHIRExtension();
            $caseExt->setUrl('urn:echelon:case-id');
            $caseExt->setValueString($dataRecord['case_id']);
            $docReference->addExtension($caseExt);
        }

        return $docReference;
    }

    public function createProvenanceResource($dataRecord, $encode = false)
    {
        if (!($dataRecord instanceof FHIRDocumentReference)) {
            throw new \BadMethodCallException("Data record should be correct instance class");
        }

        $fhirProvenanceService = new FhirProvenanceService();
        $authors = $dataRecord->getAuthor();
        $author = null;
        if (!empty($authors)) {
            $author = reset($authors); // grab the first one, as we only populate one anyways.
        }
        $fhirProvenance = $fhirProvenanceService->createProvenanceForDomainResource($dataRecord, $author);
        if ($encode) {
            return json_encode($fhirProvenance);
        } else {
            return $fhirProvenance;
        }
    }
}
