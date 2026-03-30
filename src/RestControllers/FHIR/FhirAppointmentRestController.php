<?php

/**
 * FhirAppointmentRestController handles the REST conversion for retrieving FHIR appointment resources.
 * @package openemr
 * @link      http://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\FHIR;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAppointment;
use OpenEMR\FHIR\R4\FHIRResource\FHIRBundle\FHIRBundleEntry;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\Services\AppointmentService;
use OpenEMR\Services\FHIR\FhirAppointmentService;
use OpenEMR\Services\FHIR\FhirResourcesService;
use OpenEMR\Services\FHIR\FhirValidationService;

class FhirAppointmentRestController
{
    private $fhirAppointmentService;
    private $fhirService;
    private $fhirValidate;

    public function __construct(HttpRestRequest $request)
    {
        $this->fhirAppointmentService = new FhirAppointmentService($request->getApiBaseFullUrl());
        $this->fhirService = new FhirResourcesService();
        $this->fhirValidate = new FhirValidationService();
    }

    /**
     * Creates a new FHIR appointment resource
     * @param $fhirJson The FHIR appointment resource
     * @returns 201 if the resource is created, 400 if the resource is invalid
     */
    public function post($fhirJson)
    {
        $fhirValidate = $this->fhirValidate->validate($fhirJson);
        if (!empty($fhirValidate)) {
            return RestControllerHelper::responseHandler($fhirValidate, null, 400);
        }

        $appointmentResource = new FHIRAppointment($fhirJson);
        $processingResult = $this->fhirAppointmentService->insert($appointmentResource);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 201);
    }

    /**
     * Updates an existing FHIR appointment resource
     * @param $fhirId The FHIR appointment resource id (uuid)
     * @param $fhirJson The updated FHIR appointment resource (complete resource)
     * @returns 200 if the resource is updated, 400 if the resource is invalid
     */
    public function patch($fhirId, $fhirJson)
    {
        $fhirValidate = $this->fhirValidate->validate($fhirJson);
        if (!empty($fhirValidate)) {
            return RestControllerHelper::responseHandler($fhirValidate, null, 400);
        }

        $appointmentResource = new FHIRAppointment($fhirJson);
        $processingResult = $this->fhirAppointmentService->update($fhirId, $appointmentResource);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    /**
     * Deletes an existing FHIR appointment resource
     * @param $fhirId The FHIR appointment resource id (uuid)
     * @returns 200 if the resource is deleted, 404 if not found, 500 on error
     */
    public function delete($fhirId)
    {
        $appointmentService = new AppointmentService();
        $eid = $appointmentService->getAppointmentByUuid($fhirId);
        if (empty($eid)) {
            http_response_code(404);
            return RestControllerHelper::responseHandler(['message' => 'Appointment not found'], null, 404);
        }

        try {
            $appointmentService->deleteAppointmentRecord($eid);
            return RestControllerHelper::responseHandler(['message' => 'Appointment deleted'], null, 200);
        } catch (\Exception $exception) {
            (new SystemLogger())->errorLogCaller($exception->getMessage(), ['trace' => $exception->getTraceAsString(), 'fhirId' => $fhirId]);
            return RestControllerHelper::responseHandler(['message' => 'Failed to delete appointment'], null, 500);
        }
    }

    /**
     * Queries for a single FHIR appointment resource by FHIR id
     * @param $fhirId The FHIR appointment resource id (uuid)
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @returns 200 if the operation completes successfully
     */
    public function getOne($fhirId, $puuidBind = null)
    {
        $processingResult = $this->fhirAppointmentService->getOne($fhirId, $puuidBind);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    /**
     * Queries for FHIR appointment resources using various search parameters.
     * Search parameters include:
     * - patient (puuid)
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return FHIR bundle with query results, if found
     */
    public function getAll($searchParams, $puuidBind = null)
    {
        $processingResult = $this->fhirAppointmentService->getAll($searchParams, $puuidBind);
        $bundleEntries = array();
        foreach ($processingResult->getData() as $index => $searchResult) {
            $bundleEntry = [
                'fullUrl' =>  $GLOBALS['site_addr_oath'] . ($_SERVER['REDIRECT_URL'] ?? '') . '/' . $searchResult->getId(),
                'resource' => $searchResult
            ];
            $fhirBundleEntry = new FHIRBundleEntry($bundleEntry);
            array_push($bundleEntries, $fhirBundleEntry);
        }
        $bundleSearchResult = $this->fhirService->createBundle('Appointment', $bundleEntries, false);
        $searchResponseBody = RestControllerHelper::responseHandler($bundleSearchResult, null, 200);
        return $searchResponseBody;
    }
}
