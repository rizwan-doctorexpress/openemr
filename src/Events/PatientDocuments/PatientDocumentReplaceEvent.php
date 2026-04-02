<?php

/**
 * PatientDocumentReplaceEvent - Fired after a patient document's file content is replaced.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Events\PatientDocuments;

use Symfony\Contracts\EventDispatcher\Event;

class PatientDocumentReplaceEvent extends Event
{
    const EVENT_POST_REPLACE = 'document.post.replace';

    private int $documentId;
    private int $patientId;
    private int $categoryId;
    private string $filename;
    private string $mimetype;

    public function __construct(
        int $documentId,
        int $patientId,
        int $categoryId,
        string $filename,
        string $mimetype
    ) {
        $this->documentId = $documentId;
        $this->patientId = $patientId;
        $this->categoryId = $categoryId;
        $this->filename = $filename;
        $this->mimetype = $mimetype;
    }

    public function getDocumentId(): int
    {
        return $this->documentId;
    }

    public function getPatientId(): int
    {
        return $this->patientId;
    }

    public function getCategoryId(): int
    {
        return $this->categoryId;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getMimetype(): string
    {
        return $this->mimetype;
    }
}
