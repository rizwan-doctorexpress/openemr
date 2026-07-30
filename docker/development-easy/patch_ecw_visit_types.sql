-- ============================================================
-- Patch: Rename OpenEMR appointment categories to match eCW visit type codes
-- ============================================================
-- eCW's visit type dropdown uses prefixes (**, *, ., _) as part of the
-- actual visit type code. SCH-8 must carry these prefixes for eCW to
-- accept the appointment. Without the prefix, eCW rejects with
-- "Visit Type is blank".
--
-- Run on dev: docker exec development-easy-mysql-1 sh -c \
--   "mariadb -u root -proot openemr < /tmp/patch_ecw_visit_types.sql"
-- (copy this file into the container first, or pipe it via stdin)
-- ============================================================

-- ** prefix = "New" visit types (priority display in eCW)
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '**New Chld'  WHERE `pc_catid` = 16 AND `pc_catname` = 'New Chld';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '**New Pt'    WHERE `pc_catid` = 17 AND `pc_catname` = 'New Pt';

-- * prefix = established/common visit types
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Est Child'  WHERE `pc_catid` = 18 AND `pc_catname` = 'Est Child';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Lab Visit'  WHERE `pc_catid` = 19 AND `pc_catname` = 'Lab Visit';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Medicals'   WHERE `pc_catid` = 20 AND `pc_catname` = 'Medicals';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Pharmacy'   WHERE `pc_catid` = 21 AND `pc_catname` = 'Pharmacy';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Walk In'    WHERE `pc_catid` = 22 AND `pc_catname` = 'Walk In';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*X-ray'      WHERE `pc_catid` = 23 AND `pc_catname` = 'X-ray';

-- . prefix = MC / procedure types
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '.MC NEW'     WHERE `pc_catid` = 25 AND `pc_catname` = 'MC NEW';
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '.Procedure'  WHERE `pc_catid` = 26 AND `pc_catname` = 'Procedure';

-- _ prefix = review types
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '_MC review'  WHERE `pc_catid` = 27 AND `pc_catname` = 'MC review';

-- No changes needed for these (already match eCW exactly):
--   24  Flu Vax
--   28  EST Adult
--   29  Follow-up
--   30  IV Wellnss
--   31  LFT
--   32  Nurse
--   33  Televisit
--   34  Ultrasound

-- Verify
SELECT pc_catid, pc_catname, pc_catdesc FROM openemr_postcalendar_categories WHERE pc_catid >= 16 ORDER BY pc_catid;
