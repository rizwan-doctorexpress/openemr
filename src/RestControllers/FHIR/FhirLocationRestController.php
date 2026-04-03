<?php

/**
 * FhirLocationRestController
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRLocation;
use OpenEMR\Services\FHIR\FhirLocationService;
use OpenEMR\Services\FHIR\FhirResourcesService;
use OpenEMR\Services\FHIR\FhirValidationService;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\FHIR\R4\FHIRResource\FHIRBundle\FHIRBundleEntry;

class FhirLocationRestController
{
    /**
     * @var FhirLocationService
     */
    private $fhirLocationService;

    /**
     * @var FhirResourcesService
     */
    private $fhirService;

    private $fhirValidationService;

    public function __construct()
    {
        $this->fhirLocationService = new FhirLocationService();
        $this->fhirService = new FhirResourcesService();
        $this->fhirValidationService = new FhirValidationService();
    }

    /**
     * Queries for a single FHIR location resource by FHIR id
     * @param $fhirId The FHIR location resource id (uuid)
     * @returns 200 if the operation completes successfully
     */
    public function getOne($fhirId, $patientUuid)
    {
        $processingResult = $this->fhirLocationService->getOne($fhirId, $patientUuid);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }

    /**
     * Queries for FHIR location resources using various search parameters.
     * @return FHIR bundle with query results, if found
     */
    public function getAll($searchParams, $patientUuid)
    {
        $processingResult = $this->fhirLocationService->getAll($searchParams, $patientUuid);
        $bundleEntries = array();
        foreach ($processingResult->getData() as $index => $searchResult) {
            $bundleEntry = [
                'fullUrl' =>  $GLOBALS['site_addr_oath'] . ($_SERVER['REDIRECT_URL'] ?? '') . '/' . $searchResult->getId(),
                'resource' => $searchResult
            ];
            $fhirBundleEntry = new FHIRBundleEntry($bundleEntry);
            array_push($bundleEntries, $fhirBundleEntry);
        }
        $bundleSearchResult = $this->fhirService->createBundle('Location', $bundleEntries, false);
        $searchResponseBody = RestControllerHelper::responseHandler($bundleSearchResult, null, 200);
        return $searchResponseBody;
    }

    /**
     * Creates a new FHIR Location (facility) resource
     * @param $fhirJson The FHIR Location resource
     * @returns 201 if the resource is created, 400 if the resource is invalid
     */
    public function post($fhirJson)
    {
        $fhirValidation = $this->fhirValidationService->validate($fhirJson);
        if (!empty($fhirValidation)) {
            return RestControllerHelper::responseHandler($fhirValidation, null, 400);
        }

        $location = new FHIRLocation($fhirJson);
        $processingResult = $this->fhirLocationService->insert($location);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 201);
    }

    /**
     * Updates an existing FHIR Location (facility) resource
     * @param $fhirId The FHIR Location resource id (uuid)
     * @param $fhirJson The updated FHIR Location resource
     * @returns 200 if the resource is updated, 400 if the resource is invalid
     */
    public function patch($fhirId, $fhirJson)
    {
        $fhirValidation = $this->fhirValidationService->validate($fhirJson);
        if (!empty($fhirValidation)) {
            return RestControllerHelper::responseHandler($fhirValidation, null, 400);
        }

        $location = new FHIRLocation($fhirJson);
        $processingResult = $this->fhirLocationService->update($fhirId, $location);
        return RestControllerHelper::handleFhirProcessingResult($processingResult, 200);
    }
}
