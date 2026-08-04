-- =============================================
-- Patch: Seed eCW Insurance Companies & Employers (Aug 4, 2026)
--
-- Seeds all insurance companies from the eCW Insurance Lookup into
-- OpenEMR's insurance_companies table with cms_id = eCW ID.
-- The cms_id is what gets sent in IN1-3 so eCW can match payers.
--
-- Also seeds eCW employers into employer_data (pid=0) as global templates.
--
-- Idempotent: uses INSERT ... ON DUPLICATE KEY UPDATE for insurance_companies
-- and INSERT IGNORE for addresses/phone_numbers/employer_data.
--
-- Run via: Administration > Files > SQL Patch
--   or via CLI: mysql -u root -p openemr < patch_ecw_seed_insurance_employers.sql
-- =============================================


-- ══════════════════════════════════════════════
-- PART 1: Insurance Companies
-- ══════════════════════════════════════════════

-- Use eCW ID as both internal id and cms_id.
-- ON DUPLICATE KEY UPDATE ensures cms_id is set even if company already exists.

INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`)
VALUES
  (2,  'BRITISH CAYMANIAN INSURANCE',         '2',  '', 0, '', 0, 0),
  (3,  'AETNA INTERNATIONAL',                 '3',  '', 0, '', 0, 0),
  (4,  'BAF INSURANCE CAYMAN LTD',            '4',  '', 0, '', 0, 0),
  (5,  'GENERALI WORLDWIDE INSURANCE',        '5',  '', 0, '', 0, 0),
  (6,  'PAN AMERICAN LIFE INSURANCE',         '6',  '', 0, '', 0, 0),
  (7,  'CAYMAN FIRST INSURANCE COMPANY',      '7',  '', 0, '', 0, 0),
  (8,  'CAYMED PLUS',                         '8',  '', 0, '', 0, 0),
  (9,  'GUARDIAN LIFE OF THE CARIBBEAN',      '9',  '', 0, '', 0, 0),
  (10, 'Vanguard Risk Solutions',             '10', '', 0, '', 0, 0),
  (11, 'COLONIAL GROUP INTERNATIONAL',        '11', '', 0, '', 0, 0),
  (12, 'CARIBBEAN UTILITIES COMPANY',         '12', '', 0, '', 0, 0),
  (13, 'OCCIDENTAL LIFE INSURANCE',           '13', '', 0, '', 0, 0),
  (14, 'AMERICO LIFE INSURANCE',              '14', '', 0, '', 0, 0),
  (15, 'OGIER',                               '15', '', 0, '', 0, 0),
  (16, 'COLLAS CRILL',                        '16', '', 0, '', 0, 0),
  (17, 'ISLAND HERITAGE',                     '17', '', 0, '', 0, 0),
  (18, 'Mourant',                             '18', '', 0, '', 0, 0),
  (19, 'Dart Enterprises Ltd.',               '19', '', 0, '', 0, 0),
  (20, 'JLM Foodservices',                    '20', '', 0, '', 0, 0),
  (21, 'United Healthcare Global',            '21', '', 0, '', 0, 0),
  (22, 'Daggaro',                             '22', '', 0, '', 0, 0),
  (23, 'CINICO',                              '23', '', 0, '', 0, 0),
  (24, 'CIMA',                                '24', '', 0, '', 0, 0),
  (25, 'Customs and Border Control Services', '25', '', 0, '', 0, 0),
  (26, 'Jet Blue',                            '26', '', 0, '', 0, 0),
  (27, 'Royal Cayman Islands Police Services','27', '', 0, '', 0, 0),
  (28, 'Smith''s Transport',                  '28', '', 0, '', 0, 0),
  (29, 'GMMI, Inc.',                          '29', '', 0, '', 0, 0),
  (30, 'Northview Services Ltd.',             '30', '', 0, '', 0, 0),
  (31, 'CIAA Cayman Islands Airport Authority','31', '', 0, '', 0, 0),
  (32, 'NOW Health Insurance Group',          '32', '', 0, '', 0, 0),
  (34, 'CICSA Co-operative Credit Union',     '34', '', 0, '', 0, 0),
  (35, 'Sagicor Life Insurance',              '35', '', 0, '', 0, 0),
  (36, 'One Health',                          '36', '', 0, '', 0, 0),
  (38, 'World Medical Care',                  '38', '', 0, '', 0, 0)
ON DUPLICATE KEY UPDATE
  cms_id = VALUES(cms_id),
  name   = VALUES(name);


-- ── Addresses for insurance companies ──
-- Only insert if no address exists for that foreign_id yet.

SET @a = (SELECT COALESCE(MAX(id), 0) FROM addresses);

INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`)
SELECT @a := @a + 1, t.line1, t.line2, t.city, t.state, t.zip, t.country, t.fid
FROM (
  SELECT 'PO BOX 74'                              AS line1, '' AS line2, 'George Town'      AS city, ''   AS state, ''         AS zip, 'Cayman Islands' AS country, 2  AS fid UNION ALL
  SELECT '2ND FLOOR, NORTH BUILDING',                       '', 'George Town',                     '',          '',    'Cayman Islands',        3  UNION ALL
  SELECT 'PO BOX 10389',                                    '', 'George Town',                     '',          '',    'Cayman Islands',        4  UNION ALL
  SELECT 'PO BOX 10212',                                    '', 'George Town',                     '',          '',    'Cayman Islands',        5  UNION ALL
  SELECT 'UNIT 221 MIRCOCENTER NORTH',                      '', 'George Town',                     '',          '',    'Cayman Islands',        6  UNION ALL
  SELECT '103 SOUTH CHURCH',                                '', 'George Town',                     '',          '',    'Cayman Islands',        7  UNION ALL
  SELECT 'PO BOX 31473',                                    '', 'George Town',                     '',          '',    'Cayman Islands',        8  UNION ALL
  SELECT 'PO BOX 2174',                                     '', 'George Town',                     '',          '',    'Cayman Islands',        9  UNION ALL
  SELECT 'PO BOX 2174',                                     '', 'George Town',                     '',          '',    'Cayman Islands',        10 UNION ALL
  SELECT 'COLONIAL MEDICAL INSURANCE',                      '', 'HAMILTON',                        '',          '',    'Bermuda',               11 UNION ALL
  SELECT '457 NORTH SOUND ROAD',                            '', 'George Town',                     'KY',        'KY1-1101', 'Cayman Islands',   12 UNION ALL
  SELECT 'Suites A1-A5, Cayman Business Park',              '', 'George Town',                     '',          'KY1-1001', 'Cayman Islands',   13 UNION ALL
  SELECT 'Suites A1-A5, Cayman Business Park',              '', 'George Town',                     '',          '',    'Cayman Islands',        14 UNION ALL
  SELECT '89 NEXUS WAY',                                    '', 'Grand Cayman',                    '',          'KY1-9009', 'Cayman Islands',   15 UNION ALL
  SELECT 'Floor 2, Willow House',                           '', 'George Town',                     '',          'KY1-1107', 'Cayman Islands',   16 UNION ALL
  SELECT 'PO Box 2501',                                     '', 'George Town',                     'KY',        'KY1-1104', 'Cayman Islands',   17 UNION ALL
  SELECT '94 Solaris Avenue',                               '', 'George Town',                     'KY',        'KY1-1108', 'Cayman Islands',   18 UNION ALL
  SELECT 'Suite 251, 10 Market Street',                     '', 'George Town',                     '',          'KY1-9006', 'Cayman Islands',   19 UNION ALL
  SELECT 'P.O. Box 11',                                     '', 'George Town',                     '',          '',    'Cayman Islands',        20 UNION ALL
  SELECT '9900 Bren Rd East',                               '', 'Minnetonka',                      'MN',        '55343','United States',       21 UNION ALL
  SELECT 'Landmark Sq, 64 Earth Close',                     '', '',                                '',          'KY1-9008', 'Cayman Islands',   22 UNION ALL
  SELECT 'Cayman Centre 1st Floor',                         '', 'George Town',                     '',          '',    'Cayman Islands',        23 UNION ALL
  SELECT '69 A Elgin Ave.',                                 '', '',                                '',          '',    'Cayman Islands',        27 UNION ALL
  SELECT '103 SOUTH CHURCH',                                '', '',                                '',          '',    'Cayman Islands',        31 UNION ALL
  SELECT '58 Huldah Avenue',                                '', 'George Town',                     'KY',        'KY1-1110', 'Cayman Islands',   34 UNION ALL
  SELECT '53 Market Street, Suite 3201',                    '', 'George Town',                     '',          '',    'Cayman Islands',        36 UNION ALL
  SELECT '800 SE Fourth Avenue',                            '', 'Hallandale Beach',                'FL',        '33009','United States',       38
) AS t
WHERE NOT EXISTS (SELECT 1 FROM addresses a WHERE a.foreign_id = t.fid);


-- ── Phone numbers for insurance companies ──
-- type=2 (work phone). Only insert if no phone exists for that foreign_id.

SET @p = (SELECT COALESCE(MAX(id), 0) FROM phone_numbers);

INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`)
SELECT @p := @p + 1, t.cc, t.ac, t.px, t.num, 2, t.fid
FROM (
  SELECT '1' AS cc, '345' AS ac, '949' AS px, '8411' AS num, 2  AS fid UNION ALL
  SELECT '1',       '345',       '623',       '4689',        3  UNION ALL
  SELECT '1',       '345',       '949',       '7457',        4  UNION ALL
  SELECT '1',       '345',       '747',       '2000',        5  UNION ALL
  SELECT '1',       '345',       '949',       '8304',        6  UNION ALL
  SELECT '1',       '345',       '949',       '7457',        7  UNION ALL
  SELECT '1',       '345',       '946',       '8464',        8  UNION ALL
  SELECT '1',       '345',       '949',       '5836',        9  UNION ALL
  SELECT '1',       '345',       '949',       '7822',        10 UNION ALL
  SELECT '1',       '800',       '423',       '9130',        11 UNION ALL
  SELECT '1',       '345',       '949',       '4657',        14 UNION ALL
  SELECT '1',       '345',       '949',       '4544',        16 UNION ALL
  SELECT '1',       '345',       '949',       '7280',        17 UNION ALL
  SELECT '1',       '345',       '949',       '4123',        18 UNION ALL
  SELECT '1',       '345',       '640',       '3500',        19 UNION ALL
  SELECT '1',       '345',       '945',       '1556',        20 UNION ALL
  SELECT '1',       '345',       '746',       '4565',        22 UNION ALL
  SELECT '1',       '345',       '949',       '8101',        23 UNION ALL
  SELECT '1',       '345',       '623',       '4689',        24 UNION ALL
  SELECT '1',       '345',       '623',       '4689',        26 UNION ALL
  SELECT '1',       '345',       '244',       '2932',        27 UNION ALL
  SELECT '1',       '954',       '370',       '6404',        29 UNION ALL
  SELECT '1',       '345',       '949',       '8910',        34 UNION ALL
  SELECT '1',       '345',       '745',       '5050',        36 UNION ALL
  SELECT '1',       '305',       '692',       '9009',        38
) AS t
WHERE NOT EXISTS (SELECT 1 FROM phone_numbers pn WHERE pn.foreign_id = t.fid AND pn.type = 2);


-- ══════════════════════════════════════════════
-- PART 2: Employers (global templates, pid=0)
-- ══════════════════════════════════════════════
-- eCW Employer Lookup entries seeded as employer_data with pid=0.
-- These serve as templates for autocomplete and manual assignment.

INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`)
VALUES
  ('CAYMAN ISLANDS AIRPORTS AUTHORITY', '298 Owen Roberts Drive', 'P.O. Box 10098', 'George Town', '', '', 'Cayman Islands', 0, NOW()),
  ('CICSA Co-operative Credit Union Ltd.', '58 Huldah Avenue', 'P.O.Box 1450', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW()),
  ('CIMA', 'SIX, Cricket Square', 'Elgin Avenue', 'George Town', '', '', 'Cayman Islands', 0, NOW()),
  ('CUC Cayman', '457 North Sound Road', 'P.O Box 38', 'George Town', '', '', 'Cayman Islands', 0, NOW()),
  ('Flowers Group', '', '', '', '', '', 'Cayman Islands', 0, NOW()),
  ('JLM Foodservices Ltd', 'George Town', '', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW()),
  ('Ocean Med', 'Ocean Med', '', '', '', '', 'Cayman Islands', 0, NOW());
