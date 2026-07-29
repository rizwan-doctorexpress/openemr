-- =============================================
-- Patch: Add PV1-19 (Visit Number) to SIU HL7 message templates
--
-- eCW requires a non-blank Visit Number in PV1-19 to process inbound SIU
-- messages. The default SIU template had only PV1|1|O (fields 1-2), causing
-- eCW to reject SIU^S12/S14/S22 with "visit number is blank or 0".
--
-- This patch replaces the minimal PV1|1|O segment terminator with a full
-- PV1 segment that includes {appointment.eid} in PV1-19. PV1-3 through
-- PV1-18 are padded as empty fields per HL7 2.3.
--
-- Safe to run on databases where no SIU template exists (0 rows affected).
-- =============================================

UPDATE `hl7_message_templates`
SET `template_body` = REPLACE(
    `template_body`,
    CONCAT('PV1|1|O', CHAR(13)),
    CONCAT('PV1|1|O|||||||||||||||||{appointment.eid}', CHAR(13))
)
WHERE `message_type` LIKE 'SIU^%'
  AND `active` = 1
  AND `template_body` LIKE CONCAT('%PV1|1|O', CHAR(13), '%');
