-- =============================================
-- Patch: Seed eCW Insurance Companies & Employers (Aug 4, 2026)
--
-- Seeds all insurance companies from the eCW Insurance Lookup into
-- OpenEMR's insurance_companies table with cms_id = eCW ID.
-- The cms_id is what gets sent in IN1-3 so eCW can match payers.
--
-- Also seeds eCW employers into employer_data (pid=0) as global templates.
--
-- Run via: Administration > Files > SQL Patch
--   or via CLI: mysql -u root -p openemr < sql/patch_ecw_seed_insurance_employers.sql
-- =============================================

-- ══════════════════════════════════════════════
-- PART 1: Insurance Companies (id = eCW ID, cms_id = eCW ID)
-- ══════════════════════════════════════════════

INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (2,  'BRITISH CAYMANIAN INSURANCE',          '2',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (3,  'AETNA INTERNATIONAL',                  '3',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (4,  'BAF INSURANCE CAYMAN LTD',             '4',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (5,  'GENERALI WORLDWIDE INSURANCE',         '5',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (6,  'PAN AMERICAN LIFE INSURANCE',          '6',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (7,  'CAYMAN FIRST INSURANCE COMPANY',       '7',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (8,  'CAYMED PLUS',                          '8',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (9,  'GUARDIAN LIFE OF THE CARIBBEAN',       '9',  '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (10, 'Vanguard Risk Solutions',              '10', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (11, 'COLONIAL GROUP INTERNATIONAL',         '11', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (12, 'CARIBBEAN UTILITIES COMPANY',          '12', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (13, 'OCCIDENTAL LIFE INSURANCE',            '13', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (14, 'AMERICO LIFE INSURANCE',               '14', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (15, 'OGIER',                                '15', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (16, 'COLLAS CRILL',                         '16', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (17, 'ISLAND HERITAGE',                      '17', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (18, 'Mourant',                              '18', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (19, 'Dart Enterprises Ltd.',                '19', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (20, 'JLM Foodservices',                     '20', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (21, 'United Healthcare Global',             '21', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (22, 'Daggaro',                              '22', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (23, 'CINICO',                               '23', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (24, 'CIMA',                                 '24', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (25, 'Customs and Border Control Services',  '25', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (26, 'Jet Blue',                             '26', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (27, 'Royal Cayman Islands Police Services', '27', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (28, 'Smith''s Transport',                   '28', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (29, 'GMMI, Inc.',                           '29', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (30, 'Northview Services Ltd.',              '30', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (31, 'CIAA Cayman Islands Airport Authority','31', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (32, 'NOW Health Insurance Group',           '32', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (34, 'CICSA Co-operative Credit Union',      '34', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (35, 'Sagicor Life Insurance',               '35', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (36, 'One Health',                           '36', '', 0, '', 0, 0);
INSERT IGNORE INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (38, 'World Medical Care',                   '38', '', 0, '', 0, 0);

-- Update cms_id on any existing entries that were created by inbound HL7 without it
UPDATE `insurance_companies` SET `cms_id` = '2'  WHERE `id` = 2  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '3'  WHERE `id` = 3  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '4'  WHERE `id` = 4  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '5'  WHERE `id` = 5  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '6'  WHERE `id` = 6  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '7'  WHERE `id` = 7  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '8'  WHERE `id` = 8  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '9'  WHERE `id` = 9  AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '10' WHERE `id` = 10 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '11' WHERE `id` = 11 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '12' WHERE `id` = 12 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '13' WHERE `id` = 13 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '14' WHERE `id` = 14 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '15' WHERE `id` = 15 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '16' WHERE `id` = 16 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '17' WHERE `id` = 17 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '18' WHERE `id` = 18 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '19' WHERE `id` = 19 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '20' WHERE `id` = 20 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '21' WHERE `id` = 21 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '22' WHERE `id` = 22 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '23' WHERE `id` = 23 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '24' WHERE `id` = 24 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '25' WHERE `id` = 25 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '26' WHERE `id` = 26 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '27' WHERE `id` = 27 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '28' WHERE `id` = 28 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '29' WHERE `id` = 29 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '30' WHERE `id` = 30 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '31' WHERE `id` = 31 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '32' WHERE `id` = 32 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '34' WHERE `id` = 34 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '35' WHERE `id` = 35 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '36' WHERE `id` = 36 AND (`cms_id` IS NULL OR `cms_id` = '');
UPDATE `insurance_companies` SET `cms_id` = '38' WHERE `id` = 38 AND (`cms_id` IS NULL OR `cms_id` = '');

-- ══════════════════════════════════════════════
-- PART 2: Addresses (id = 90000 + company_id)
-- ══════════════════════════════════════════════

INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90002, 'PO BOX 74',                             '', 'George Town',      '',   '',         'Cayman Islands', 2);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90003, '2ND FLOOR, NORTH BUILDING',              '', 'George Town',      '',   '',         'Cayman Islands', 3);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90004, 'PO BOX 10389',                           '', 'George Town',      '',   '',         'Cayman Islands', 4);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90005, 'PO BOX 10212',                           '', 'George Town',      '',   '',         'Cayman Islands', 5);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90006, 'UNIT 221 MIRCOCENTER NORTH',             '', 'George Town',      '',   '',         'Cayman Islands', 6);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90007, '103 SOUTH CHURCH',                       '', 'George Town',      '',   '',         'Cayman Islands', 7);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90008, 'PO BOX 31473',                           '', 'George Town',      '',   '',         'Cayman Islands', 8);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90009, 'PO BOX 2174',                            '', 'George Town',      '',   '',         'Cayman Islands', 9);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90010, 'PO BOX 2174',                            '', 'George Town',      '',   '',         'Cayman Islands', 10);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90011, 'COLONIAL MEDICAL INSURANCE',             '', 'HAMILTON',         '',   '',         'Bermuda',        11);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90012, '457 NORTH SOUND ROAD',                   '', 'George Town',      'KY', 'KY1-1101', 'Cayman Islands', 12);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90013, 'Suites A1-A5, Cayman Business Park',     '', 'George Town',      '',   'KY1-1001', 'Cayman Islands', 13);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90014, 'Suites A1-A5, Cayman Business Park',     '', 'George Town',      '',   '',         'Cayman Islands', 14);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90015, '89 NEXUS WAY',                           '', 'Grand Cayman',     '',   'KY1-9009', 'Cayman Islands', 15);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90016, 'Floor 2, Willow House',                  '', 'George Town',      '',   'KY1-1107', 'Cayman Islands', 16);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90017, 'PO Box 2501',                            '', 'George Town',      'KY', 'KY1-1104', 'Cayman Islands', 17);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90018, '94 Solaris Avenue',                      '', 'George Town',      'KY', 'KY1-1108', 'Cayman Islands', 18);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90019, 'Suite 251, 10 Market Street',            '', 'George Town',      '',   'KY1-9006', 'Cayman Islands', 19);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90020, 'P.O. Box 11',                            '', 'George Town',      '',   '',         'Cayman Islands', 20);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90021, '9900 Bren Rd East',                      '', 'Minnetonka',       'MN', '55343',    'United States',  21);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90022, 'Landmark Sq, 64 Earth Close',            '', '',                 '',   'KY1-9008', 'Cayman Islands', 22);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90023, 'Cayman Centre 1st Floor',                '', 'George Town',      '',   '',         'Cayman Islands', 23);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90027, '69 A Elgin Ave.',                        '', '',                 '',   '',         'Cayman Islands', 27);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90031, '103 SOUTH CHURCH',                       '', '',                 '',   '',         'Cayman Islands', 31);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90034, '58 Huldah Avenue',                       '', 'George Town',      'KY', 'KY1-1110', 'Cayman Islands', 34);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90036, '53 Market Street, Suite 3201',           '', 'George Town',      '',   '',         'Cayman Islands', 36);
INSERT IGNORE INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90038, '800 SE Fourth Avenue',                   '', 'Hallandale Beach', 'FL', '33009',    'United States',  38);

-- ══════════════════════════════════════════════
-- PART 3: Phone Numbers (id = 80000 + company_id, type=2 work)
-- ══════════════════════════════════════════════

INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80002, '1', '345', '949', '8411', 2, 2);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80003, '1', '345', '623', '4689', 2, 3);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80004, '1', '345', '949', '7457', 2, 4);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80005, '1', '345', '747', '2000', 2, 5);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80006, '1', '345', '949', '8304', 2, 6);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80007, '1', '345', '949', '7457', 2, 7);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80008, '1', '345', '946', '8464', 2, 8);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80009, '1', '345', '949', '5836', 2, 9);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80010, '1', '345', '949', '7822', 2, 10);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80011, '1', '800', '423', '9130', 2, 11);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80014, '1', '345', '949', '4657', 2, 14);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80016, '1', '345', '949', '4544', 2, 16);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80017, '1', '345', '949', '7280', 2, 17);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80018, '1', '345', '949', '4123', 2, 18);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80019, '1', '345', '640', '3500', 2, 19);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80020, '1', '345', '945', '1556', 2, 20);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80022, '1', '345', '746', '4565', 2, 22);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80023, '1', '345', '949', '8101', 2, 23);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80024, '1', '345', '623', '4689', 2, 24);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80026, '1', '345', '623', '4689', 2, 26);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80027, '1', '345', '244', '2932', 2, 27);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80029, '1', '954', '370', '6404', 2, 29);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80034, '1', '345', '949', '8910', 2, 34);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80036, '1', '345', '745', '5050', 2, 36);
INSERT IGNORE INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80038, '1', '305', '692', '9009', 2, 38);

-- ══════════════════════════════════════════════
-- PART 4: Employers (global templates, pid=0)
-- ══════════════════════════════════════════════

INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CAYMAN ISLANDS AIRPORTS AUTHORITY', '298 Owen Roberts Drive', 'P.O. Box 10098', 'George Town', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CICSA Co-operative Credit Union Ltd.', '58 Huldah Avenue', 'P.O.Box 1450', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CIMA', 'SIX, Cricket Square', 'Elgin Avenue', 'George Town', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CUC Cayman', '457 North Sound Road', 'P.O Box 38', 'George Town', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('Flowers Group', '', '', '', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('JLM Foodservices Ltd', 'George Town', '', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW());
INSERT IGNORE INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('Ocean Med', 'Ocean Med', '', '', '', '', 'Cayman Islands', 0, NOW());
