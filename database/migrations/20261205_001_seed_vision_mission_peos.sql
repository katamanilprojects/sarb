-- ============================================================================
-- Seed Official JNTUACEA Vision, Mission & Program Educational Objectives (PEOs)
-- Source: Official saved website HTML files in /vision_mission/
-- Effective From Year: 2020 (inherited by all batches with admission_year >= 2020)
-- Safe & Idempotent: Checks existence before inserting (handles NULL keys safely)
-- ============================================================================

START TRANSACTION;

-- ----------------------------------------------------------------------------
-- 1. VISION & MISSION (11 Records: 1 Institute + 10 Active Departments)
--    Format matches BatchOBEService::saveMasterVisionMission()
--    mission_statements JSON object: {"M1": "...", "M2": "..."}
-- ----------------------------------------------------------------------------

-- 1.0 Institute (dept_id = NULL) — Source: jntuacea_vision_mission_goals.html
DELETE FROM `vision_mission` WHERE `dept_id` IS NULL AND `effective_from_year` = 2020;
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    NULL,
    2020,
    'Committed to expanding the horizon and inspiring young minds towards academic excellence. Scaling new heights through advanced research and innovative techniques to keep pace with the ever-changing needs of industry and society.',
    '{"M1":"Identify and implement forward-looking solutions to critical scientific problems.","M2":"Transform technology into a principal instrument for economic development and quality of life."}',
    1
);

-- 1.1 Civil Engineering (dept_id = 1) — Source: civil_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    1,
    2020,
    'Committed to expanding the horizon and inspiring young minds towards academic excellence in the field of Civil Engineering. Aims at scaling new heights in Civil Engineering through advanced research and innovative technologies to keep pace with the changing needs of industry and society at large.',
    '{"M1":"To identify and implement proven, prevention oriented, forward looking solutions to critical scientific and technological problems in Civil Engineering.","M2":"To make technology a principal instrument of economic development of the country and to improve the quality of life of the people through technological education, innovation, research, training and consultancy especially through technologies related to Civil Engineering."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.2 Electrical & Electronics Engineering (dept_id = 2) — Source: eee_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    2,
    2020,
    'Committed to expanding the horizon and inspiring young minds towards academic excellence. Aims at scaling new heights in Electrical and Electronics Engineering through advanced research and innovative technologies to keep pace with the changing needs of industry and society at large.',
    '{"M1":"To identify and implement proven, prevention oriented, forward looking solutions to critical scientific and technological problems in Electrical and Electronics Engineering.","M2":"To make technology a principal instrument of economic development of the country and to improve the quality of life of the people through technological education, innovation, research, training and consultancy."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.3 Mechanical Engineering (dept_id = 3) — Source: me_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    3,
    2020,
    'To be a centre of excellence in the field of Mechanical Engineering for providing its students and faculty with opportunities to excel in education and targeted research themes in emerging areas.',
    '{"M1":"Providing students with sound mechanical engineering knowledge, practices, skills and training.","M2":"Enriching the quality of life of students through teaching, research, internships, outreach programs and symposiums."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.4 Electronics & Communication Engineering (dept_id = 4) — Source: ece_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    4,
    2020,
    'To produce globally competitive and socially sensitized engineering graduates and to bring out quality research in the frontier areas of Electronics & Communication Engineering.',
    '{"M1":"To provide quality and contemporary education in the domain of Electronics & Communication Engineering through a periodically updated curriculum, state-of-the-art laboratory facilities, collaborative ventures with industries, and an effective teaching-learning process, while fostering professional ethics, social responsibility, and a commitment to sustainable development.","M2":"To impart essential knowledge, foster research, and promote innovative technologies in Electronics & Communication Engineering, while cultivating teamwork and ethical practices in students to meet the evolving expectations of industry and society."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.5 Computer Science & Engineering (dept_id = 5) — Source: cse_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    5,
    2020,
    'To become a center of excellence in computer science education and research by imparting students with latest technical skills through high quality teaching methodologies supplemented with practical orientation to face the challenges in the field of computer science and engineering for the benefit of the society.',
    '{"M1":"To educate and train next generation computer professionals with strong theoretical and practical foundations in computer science discipline.","M2":"To amplify the hidden technical skills in the graduates by cultivating research and applied attitude in the field of computer science and engineering.","M3":"To instill value-based professional behavior and strong ethical morals in the graduates and motivate them to apply their knowledge for the benefit of society."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.6 Chemical Engineering (dept_id = 6) — Source: chemicalengg_vision_mission.html (Department Vision & Mission)
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    6,
    2020,
    'To become a globally recognized Chemical Engineering program coupled with excellence in education, training, research and consultancy, serving as a valuable resource for industry and society. To inspire young minds towards academic excellence through advanced research and innovative technologies coupled with professional ethics and human values.',
    '{"M1":"To provide students with a strong curriculum in basic sciences, process systems and design, unit operations, and modern experimental and computing techniques to develop competent chemical engineers with strong professional ethics.","M2":"To develop infrastructure that promotes internationally recognized research, creativity, and an entrepreneurial culture.","M3":"To foster ethical leadership supporting administration, governance and advancement of chemical engineering education and profession.","M4":"To undertake collaborative projects and consultancy works enabling long-term interaction with academia, industry and research organizations."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.7 Humanities & Social Sciences (dept_id = 23) — Source: humanities_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    23,
    2020,
    'The vision of the Dept. of HSS is to integrate academic excellence with civic responsibilities.',
    '{"M1":"To support collaboration among the disciplines.","M2":"To create global citizens equipped with 21st century skills."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.8 Physics (dept_id = 24) — Source: physics_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    24,
    2020,
    'Committed to expanding the horizon and inspiring young minds towards academic excellence. To build a foundation for excellence and encourage the development of the institution as a premier institution by igniting and promoting enthusiasm, interest and passion, in the study of physics as a part of the curriculum.',
    '{"M1":"To awaken the young minds and discover their talents both in theory and in practical physics through dedication towards teaching.","M2":"To develop strategy in the department for continuous improvement."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.9 Chemistry (dept_id = 25) — Source: chemistry_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    25,
    2020,
    'The Chemistry Department prepares students for a diverse and changing world. We strive to contribute to a chemically literate society through teaching, scholarship, and service. Chemistry is the international expert in providing excellence in education, initiating research, and inspiring an environment that ignites young minds.',
    '{"M1":"The Chemistry Department provides rigorous preparation of citizens whose career paths require expertise in chemistry.","M2":"We are dedicated to rigorous standards of content knowledge, communication skills, research quality, and professional behavior.","M3":"We are committed to demonstrating science as a human endeavor and as a way to understand the natural world.","M4":"The faculty in the Chemistry Department see themselves as resources for our units, university, state, nation, and world."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;

-- 1.10 Mathematics (dept_id = 26) — Source: maths_vision_mission.html
INSERT INTO `vision_mission` (`dept_id`, `effective_from_year`, `vision_statement`, `mission_statements`, `is_active`)
VALUES (
    26,
    2020,
    'We share the vision of developing our intellectually vigorous community of students and faculty together engaging in research, teaching and learning that advance knowledge in diverse areas of Mathematics and support current progress in Science and Technology.',
    '{"M1":"Making engineers to develop Mathematical thinking and applying it to solve complex engineering problems, designing Mathematical modeling for systems involving global level technology."}',
    1
)
ON DUPLICATE KEY UPDATE
    `vision_statement` = VALUES(`vision_statement`),
    `mission_statements` = VALUES(`mission_statements`),
    `is_active` = 1;


-- ----------------------------------------------------------------------------
-- 2. MASTER PROGRAM EDUCATIONAL OBJECTIVES (PEOs) — 20 Records across 6 B.Tech Depts
--    program_id = 1 (B.Tech), spec_id = NULL (department master), batch_id = NULL
--    Clears any prior master rows for (dept_id IN 1..6, program_id=1, spec_id IS NULL,
--    batch_id IS NULL, effective_from_year=2020) before inserting to stay 100% idempotent.
-- ----------------------------------------------------------------------------

DELETE FROM `peos`
WHERE `dept_id` IN (1, 2, 3, 4, 5, 6)
  AND `program_id` = 1
  AND `spec_id` IS NULL
  AND `batch_id` IS NULL
  AND `effective_from_year` = 2020;

-- 2.1 Civil Engineering (dept_id = 1) — Source: civil_peos_pos_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(1, 1, NULL, NULL, 'PEO1', NULL, 'To provide the students a solid foundation in mathematical, scientific and engineering fundamentals required to solve Civil Engineering problems and also to pursue higher studies in any specialization of Civil Engineering.', 2.00, 2020, 1, 1),
(1, 1, NULL, NULL, 'PEO2', NULL, 'To train the students over a wide spectrum of civil engineering subjects so that they can comprehend, analyze, design and create systems and solutions for real life problems.', 2.00, 2020, 2, 1),
(1, 1, NULL, NULL, 'PEO3', NULL, 'To provide the students the skills required for higher learning as well as to succeed in professional career with a base for lifelong learning process and to imbibe professional and ethical attitude, effective communication skills and ability to relate Engineering issues to broader social needs.', 2.00, 2020, 3, 1);

-- 2.2 Electrical & Electronics Engineering (dept_id = 2) — Source: eee_peo_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(2, 1, NULL, NULL, 'PEO1', NULL, 'To excel in professional career and/or higher education by acquiring knowledge in Basic Sciences, Basic Electrical Sciences, Power Systems, Power Electronics, Electrical Drives and Electronics.', 2.00, 2020, 1, 1),
(2, 1, NULL, NULL, 'PEO2', NULL, 'To identify societal problems and design Electrical systems using latest technologies which are technically sound, economically feasible and socially acceptable.', 2.00, 2020, 2, 1),
(2, 1, NULL, NULL, 'PEO3', NULL, 'To exhibit professionalism, ethical attitude, communication skills, teamwork in their profession and adapt to current technological trends through continuous professional development.', 2.00, 2020, 3, 1);

-- 2.3 Mechanical Engineering (dept_id = 3) — Source: me_peo_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(3, 1, NULL, NULL, 'PEO1', 'Successful Career', 'Graduates of the program will have successful technical or professional careers.', 2.00, 2020, 1, 1),
(3, 1, NULL, NULL, 'PEO2', 'Life Long Learning', 'Graduates of the program will continue to learn and adapt in a world of constantly evolving technology.', 2.00, 2020, 2, 1),
(3, 1, NULL, NULL, 'PEO3', 'Service to Society', 'Graduates of the program will have the capability to work with multidisciplinary teams to implement innovative ideas ethically for uplifting the society.', 2.00, 2020, 3, 1);

-- 2.4 Electronics & Communication Engineering (dept_id = 4) — Source: ece_peo_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(4, 1, NULL, NULL, 'PEO1', NULL, 'Graduates will apply core principles of electronics and communication engineering to analyse, design, and develop innovative solutions for complex engineering problems.', 2.00, 2020, 1, 1),
(4, 1, NULL, NULL, 'PEO2', NULL, 'Graduates will adapt to emerging technologies such as IoT, VLSI, AI/ML, and 5G/6G by continuously upgrading their knowledge through research, higher education and professional development.', 2.00, 2020, 2, 1),
(4, 1, NULL, NULL, 'PEO3', NULL, 'Graduates will integrate electronics, communication, and computing technologies to contribute to interdisciplinary projects, fostering entrepreneurship and innovation for societal and industrial advancements.', 2.00, 2020, 3, 1),
(4, 1, NULL, NULL, 'PEO4', NULL, 'Graduates will demonstrate effective communication, teamwork, leadership and ethical responsibility contributing to sustainable development and addressing global challenges through engineering solutions.', 2.00, 2020, 4, 1);

-- 2.5 Computer Science & Engineering (dept_id = 5) — Source: cse_peo_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(5, 1, NULL, NULL, 'PEO1', NULL, 'Graduates of the program are adequately prepared to be employed in IT industries and Public Sector companies by forecasting a logical and practical approach to problem solving that would prepare them to function effectively as skilled computer engineers.', 2.00, 2020, 1, 1),
(5, 1, NULL, NULL, 'PEO2', NULL, 'To impart students with solid foundation in mathematics, computing and core engineering fundamentals so as to help them to excel in their professional career or higher education.', 2.00, 2020, 2, 1),
(5, 1, NULL, NULL, 'PEO3', NULL, 'To promote lifelong learning by encouraging research and an attitude to apply the basic theories learnt during their graduation, leading to creativity and productivity in their respective fields.', 2.00, 2020, 3, 1),
(5, 1, NULL, NULL, 'PEO4', NULL, 'To inculcate students with leadership qualities, communication skills and ethical behavior as IT professionals that can lead to positive impact of technology on society.', 2.00, 2020, 4, 1);

-- 2.6 Chemical Engineering (dept_id = 6) — Source: chemicalengg_peo_pso.html
INSERT INTO `peos` (`dept_id`, `program_id`, `spec_id`, `batch_id`, `peo_code`, `peo_title`, `peo_description`, `target_score`, `effective_from_year`, `sort_order`, `is_active`) VALUES
(6, 1, NULL, NULL, 'PEO1', NULL, 'To prepare the graduates for successful careers in industry and/or to excel in pursuit of higher studies.', 2.00, 2020, 1, 1),
(6, 1, NULL, NULL, 'PEO2', NULL, 'To provide graduates with the necessary Chemical Engineering skills required for the workforce including knowledge of Chemical and Allied Engineering techniques and the ability to utilize science, mathematics, and engineering principles to analyze and solve problems essential to societal needs.', 2.00, 2020, 2, 1),
(6, 1, NULL, NULL, 'PEO3', NULL, 'To provide graduates with professional skills necessary to be effective and succeed in the modern workforce including teamwork, effective communication, ethics and professionalism.', 2.00, 2020, 3, 1);

COMMIT;
