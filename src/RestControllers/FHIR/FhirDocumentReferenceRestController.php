<?php

/**
 * FhirDocumentReferenceController.php
 * @package openemr
 * @link      http://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\FHIR;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRDocumentReference;
use OpenEMR\Services\FHIR\FhirCareTeamService;
use OpenEMR\Services\FHIR\FhirDocumentReferenceService;
use OpenEMR\Services\FHIR\FhirResourcesService;
use OpenEMR\Services\FHIR\FhirValidationService;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\FHIR\R4\FHIRResource\FHIRBundle\FHIRBundleEntry;
use OpenEMR\Validators\ProcessingResult;

class FhirDocumentReferenceRestController
{
    private $fhirService;

    /**
     * @var FhirDocumentReferenceService
     */
    private $service;

    public function __construct(HttpRestRequest $request)
    {
        $this->fhirService = new FhirResourcesService();
        $this->service = new FhirDocumentReferenceService($request->getApiBaseFullUrl());
    }

    /**
     * Queries for a single FHIR location resource by FHIR id
     * @param $fhirId The FHIR location resource id (uuid)
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @returns 200 if the operation completes successfully
     */
    public function getOne($fhirId, $puuidBind = null)
    {
        $processingResult = $this->service->getOne($fhirId, $puuidBind);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    /**
     * Queries for FHIR location resources using various search parameters.
     * @param $puuidBind - Optional variable to only allow visibility of the patient with this puuid.
     * @return FHIR bundle with query results, if found
     */
    public function getAll($searchParams, $puuidBind = null)
    {
        $processingResult = $this->service->getAll($searchParams, $puuidBind);
        $bundleEntries = array();
        foreach ($processingResult->getData() as $index => $searchResult) {
            $bundleEntry = [
                'fullUrl' =>  $GLOBALS['site_addr_oath'] . ($_SERVER['REDIRECT_URL'] ?? '') . '/' . $searchResult->getId(),
                'resource' => $searchResult
            ];
            $fhirBundleEntry = new FHIRBundleEntry($bundleEntry);
            array_push($bundleEntries, $fhirBundleEntry);
        }
        $bundleSearchResult = $this->fhirService->createBundle('DocumentReference', $bundleEntries, false);
        $searchResponseBody = RestControllerHelper::responseHandler($bundleSearchResult, null, 200);
        return $searchResponseBody;
    }

    /**
     * Creates a new FHIR DocumentReference resource
     * @param array $fhirJson The FHIR DocumentReference resource as JSON array
     * @returns 201 if the resource is created, 400 if the resource is invalid
     */
    public function post($fhirJson)
    {
        $fhirResource = new FHIRDocumentReference($fhirJson);
        $processingResult = $this->service->insert($fhirResource);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 201);
    }

    /**
     * Updates an existing FHIR DocumentReference resource
     * @param string $fhirId The FHIR DocumentReference resource id (uuid)
     * @param array $fhirJson The updated FHIR DocumentReference resource
     * @returns 200 if the resource is updated, 400 if the resource is invalid
     */
    public function patch($fhirId, $fhirJson)
    {
        $fhirResource = new FHIRDocumentReference($fhirJson);
        $processingResult = $this->service->update($fhirId, $fhirResource);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    /**
     * Deletes an existing FHIR DocumentReference resource (soft delete)
     * @param string $fhirId The FHIR DocumentReference resource id (uuid)
     * @returns 200 if the resource is deleted, 404 if not found
     */
    public function delete($fhirId)
    {
        $doc = \Document::getDocumentForUuid($fhirId);
        if (empty($doc)) {
            http_response_code(404);
            return RestControllerHelper::responseHandler(['message' => 'DocumentReference not found'], null, 404);
        }

        try {
            $doc->process_deleted();
            return RestControllerHelper::responseHandler(['message' => 'DocumentReference deleted'], null, 200);
        } catch (\Exception $exception) {
            (new SystemLogger())->errorLogCaller($exception->getMessage(), ['trace' => $exception->getTraceAsString(), 'fhirId' => $fhirId]);
            return RestControllerHelper::responseHandler(['message' => 'Failed to delete DocumentReference'], null, 500);
        }
    }
}
