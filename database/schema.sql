-- ============================================================
--  complaint_db  |  Web Programming (3160713)
--  Enrollment   :  230210107042  |  U = 42
--  Domain       :  D2  - Lighting & Electrical Fault
--  Area Model   :  A2  - Campus > Building > Spot
--  SLA          :  6h initial  /  54h resolution
--  Special Rule :  Even U - reopen needs supervisor approval
--  Report       :  R6  - Area-wise complaint trend
-- ============================================================

CREATE DATABASE IF NOT EXISTS complaint_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE complaint_db;

-- ------------------------------------------------------------
-- 1. roles
--    Static lookup: 1=Admin/Supervisor  2=Staff  3=User
-- ------------------------------------------------------------
CREATE TABLE roles (
    role_id     TINYINT UNSIGNED    NOT NULL AUTO_INCREMENT,
    role_name   VARCHAR(30)         NOT NULL,
    role_slug   VARCHAR(20)         NOT NULL,       -- 'admin' | 'staff' | 'user'
    created_at  TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (role_id),
    UNIQUE  KEY uq_role_slug (role_slug)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 2. users
-- ------------------------------------------------------------
CREATE TABLE users (
    usr_id          INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    role_id         TINYINT UNSIGNED    NOT NULL,
    full_name       VARCHAR(100)        NOT NULL,
    email           VARCHAR(120)        NOT NULL,
    phone           VARCHAR(15)             NULL,
    pwd_hash        VARCHAR(255)        NOT NULL,   -- bcrypt via password_hash()
    is_active       TINYINT(1)          NOT NULL DEFAULT 1,
    created_at      TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login      TIMESTAMP               NULL,

    PRIMARY KEY (usr_id),
    UNIQUE  KEY uq_email      (email),
    CONSTRAINT fk_usr_role
        FOREIGN KEY (role_id) REFERENCES roles(role_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 3. area_master
--    A2 hierarchy: Campus(lvl=1) > Building(lvl=2) > Spot(lvl=3)
--    Self-referencing: parent_id NULL means top-level (Campus)
-- ------------------------------------------------------------
CREATE TABLE area_master (
    area_id     SMALLINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    parent_id   SMALLINT UNSIGNED       NULL,           -- NULL = Campus level
    area_name   VARCHAR(100)        NOT NULL,
    area_lvl    TINYINT UNSIGNED    NOT NULL,           -- 1=Campus 2=Building 3=Spot
    is_active   TINYINT(1)          NOT NULL DEFAULT 1,
    created_at  TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (area_id),
    CONSTRAINT fk_area_parent
        FOREIGN KEY (parent_id) REFERENCES area_master(area_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_area_lvl    (area_lvl),
    INDEX idx_area_parent (parent_id)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 4. complaint_categories
--    Scoped to D2: Lighting & Electrical Fault domain
-- ------------------------------------------------------------
CREATE TABLE complaint_categories (
    cat_id      SMALLINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    cat_name    VARCHAR(100)        NOT NULL,
    cat_desc    VARCHAR(255)            NULL,
    is_active   TINYINT(1)          NOT NULL DEFAULT 1,
    created_at  TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (cat_id),
    UNIQUE KEY uq_cat_name (cat_name)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 5. status_master
--    Valid workflow statuses + allowed transitions stored as JSON
--    Prevents invalid status jumps at DB + app level
-- ------------------------------------------------------------
CREATE TABLE status_master (
    status_id       TINYINT UNSIGNED    NOT NULL AUTO_INCREMENT,
    status_name     VARCHAR(30)         NOT NULL,
    status_slug     VARCHAR(20)         NOT NULL,
    -- comma-separated next allowed status_slugs
    allowed_next    VARCHAR(150)            NULL,
    color_code      VARCHAR(7)          NOT NULL DEFAULT '#6c757d',

    PRIMARY KEY (status_id),
    UNIQUE KEY uq_status_slug (status_slug)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 6. complaints  (core table)
-- ------------------------------------------------------------
CREATE TABLE complaints (
    cmplt_id        INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    cmplt_code      VARCHAR(20)         NOT NULL,   -- eg. EL-2024-00001
    usr_id          INT UNSIGNED        NOT NULL,   -- complainant
    cat_id          SMALLINT UNSIGNED   NOT NULL,
    area_id         SMALLINT UNSIGNED   NOT NULL,   -- must be lvl=3 (Spot)
    exact_loc       VARCHAR(255)        NOT NULL,   -- free-text pinpoint
    title           VARCHAR(200)        NOT NULL,
    description     TEXT                NOT NULL,
    priority        ENUM('low','medium','high','critical')
                                        NOT NULL DEFAULT 'medium',
    status_id       TINYINT UNSIGNED    NOT NULL,
    -- SLA tracking (U=42: 6h initial / 54h resolution)
    SLA_response_dl DATETIME                NULL,   -- submitted_at + 6h
    SLA_resolve_dl  DATETIME                NULL,   -- submitted_at + 54h
    is_escalated    TINYINT(1)          NOT NULL DEFAULT 0,
    -- Even-U special rule: reopen flag + approval
    reopen_requested    TINYINT(1)      NOT NULL DEFAULT 0,
    reopen_approved     TINYINT(1)      NOT NULL DEFAULT 0,
    -- Duplicate detection
    is_duplicate    TINYINT(1)          NOT NULL DEFAULT 0,
    parent_cmplt_id INT UNSIGNED            NULL,   -- points to original if duplicate
    submitted_at    TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at       DATETIME                NULL,

    PRIMARY KEY (cmplt_id),
    UNIQUE  KEY uq_cmplt_code   (cmplt_code),
    CONSTRAINT fk_cmplt_usr
        FOREIGN KEY (usr_id)    REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_cmplt_cat
        FOREIGN KEY (cat_id)    REFERENCES complaint_categories(cat_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_cmplt_area
        FOREIGN KEY (area_id)   REFERENCES area_master(area_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_cmplt_status
        FOREIGN KEY (status_id) REFERENCES status_master(status_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_cmplt_parent
        FOREIGN KEY (parent_cmplt_id) REFERENCES complaints(cmplt_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_cmplt_status      (status_id),
    INDEX idx_cmplt_usr         (usr_id),
    INDEX idx_cmplt_area        (area_id),
    INDEX idx_cmplt_submitted   (submitted_at),
    INDEX idx_cmplt_escalated   (is_escalated)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 7. complaint_attachments
--    Complaint proof (on register) + action proof (on resolve)
-- ------------------------------------------------------------
CREATE TABLE complaint_attachments (
    attach_id       INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    cmplt_id        INT UNSIGNED        NOT NULL,
    uploaded_by     INT UNSIGNED        NOT NULL,   -- usr_id
    attach_type     ENUM('proof','action_proof')
                                        NOT NULL DEFAULT 'proof',
    orig_name       VARCHAR(255)        NOT NULL,   -- original filename
    stored_name     VARCHAR(255)        NOT NULL,   -- renamed on server
    file_size_kb    SMALLINT UNSIGNED   NOT NULL,
    mime_type       VARCHAR(80)         NOT NULL,
    uploaded_at     TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (attach_id),
    CONSTRAINT fk_attach_cmplt
        FOREIGN KEY (cmplt_id)      REFERENCES complaints(cmplt_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_attach_usr
        FOREIGN KEY (uploaded_by)   REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_attach_cmplt (cmplt_id)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 8. complaint_history
--    Every status change, remark, updater — immutable audit log
-- ------------------------------------------------------------
CREATE TABLE complaint_history (
    hist_id         INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    cmplt_id        INT UNSIGNED        NOT NULL,
    changed_by      INT UNSIGNED        NOT NULL,   -- usr_id
    old_status_id   TINYINT UNSIGNED        NULL,
    new_status_id   TINYINT UNSIGNED    NOT NULL,
    remark          VARCHAR(500)            NULL,
    changed_at      TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (hist_id),
    CONSTRAINT fk_hist_cmplt
        FOREIGN KEY (cmplt_id)      REFERENCES complaints(cmplt_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_hist_usr
        FOREIGN KEY (changed_by)    REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_hist_old_status
        FOREIGN KEY (old_status_id) REFERENCES status_master(status_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_hist_new_status
        FOREIGN KEY (new_status_id) REFERENCES status_master(status_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_hist_cmplt (cmplt_id),
    INDEX idx_hist_date  (changed_at)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 9. assignments
--    Admin assigns complaint to staff member
-- ------------------------------------------------------------
CREATE TABLE assignments (
    assign_id       INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    cmplt_id        INT UNSIGNED        NOT NULL,
    staff_id        INT UNSIGNED        NOT NULL,
    assigned_by     INT UNSIGNED        NOT NULL,   -- admin usr_id
    assigned_at     TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active       TINYINT(1)          NOT NULL DEFAULT 1,  -- 0 = reassigned
    note            VARCHAR(300)            NULL,

    PRIMARY KEY (assign_id),
    CONSTRAINT fk_assign_cmplt
        FOREIGN KEY (cmplt_id)      REFERENCES complaints(cmplt_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_assign_staff
        FOREIGN KEY (staff_id)      REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assign_admin
        FOREIGN KEY (assigned_by)   REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_assign_cmplt  (cmplt_id),
    INDEX idx_assign_staff  (staff_id)
) ENGINE=InnoDB;


-- ------------------------------------------------------------
-- 10. feedback
--     Complainant rates resolution after closure
-- ------------------------------------------------------------
CREATE TABLE feedback (
    fb_id           INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    cmplt_id        INT UNSIGNED        NOT NULL,
    given_by        INT UNSIGNED        NOT NULL,   -- complainant usr_id
    rating          TINYINT UNSIGNED    NOT NULL,   -- 1-5
    comments        VARCHAR(500)            NULL,
    submitted_at    TIMESTAMP           NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (fb_id),
    UNIQUE KEY uq_fb_cmplt (cmplt_id),              -- one feedback per complaint
    CONSTRAINT fk_fb_cmplt
        FOREIGN KEY (cmplt_id)  REFERENCES complaints(cmplt_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_fb_usr
        FOREIGN KEY (given_by)  REFERENCES users(usr_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB;


-- ============================================================
--  SEED DATA
-- ============================================================

-- Roles
INSERT INTO roles (role_name, role_slug) VALUES
    ('Supervisor / Admin',  'admin'),
    ('Staff / Operator',    'staff'),
    ('Complainant',         'user');


-- Status master with workflow transitions
INSERT INTO status_master (status_name, status_slug, allowed_next, color_code) VALUES
    ('Submitted',   'submitted',    'verified,escalated',               '#0d6efd'),
    ('Verified',    'verified',     'assigned,escalated',               '#6610f2'),
    ('Assigned',    'assigned',     'in_progress,escalated',            '#fd7e14'),
    ('In Progress', 'in_progress',  'resolved,escalated',               '#ffc107'),
    ('Resolved',    'resolved',     'closed,reopened',                  '#198754'),
    ('Closed',      'closed',       '',                                  '#6c757d'),
    ('Reopened',    'reopened',     'assigned,escalated',               '#dc3545'),
    ('Escalated',   'escalated',    'assigned,closed',                  '#b02a37');


-- Complaint categories  (D2: Lighting & Electrical Fault)
INSERT INTO complaint_categories (cat_name, cat_desc) VALUES
    ('Street Light Outage',         'Street or pathway lights not working'),
    ('Classroom Light Failure',     'Tube lights or LEDs non-functional in classroom'),
    ('Lab Electrical Fault',        'Power sockets, MCBs, wiring issues in labs'),
    ('Flickering Lights',           'Lights flickering causing discomfort'),
    ('Short Circuit / Spark',       'Exposed wiring or short circuit hazard'),
    ('Power Outage - Partial',      'Specific wing or floor without power'),
    ('Generator / UPS Failure',     'Backup power not kicking in'),
    ('Electrical Panel Issue',      'Main distribution board fault');


-- Area master  (A2: Campus > Building > Spot)
-- Level 1: Campus
INSERT INTO area_master (parent_id, area_name, area_lvl) VALUES
    (NULL, 'GEC Bhavnagar Main Campus', 1);

-- Level 2: Buildings  (parent = campus id = 1)
INSERT INTO area_master (parent_id, area_name, area_lvl) VALUES
    (1, 'A Block - Academic',       2),
    (1, 'B Block - Labs',           2),
    (1, 'C Block - Admin',          2),
    (1, 'Library Building',         2),
    (1, 'Canteen & Common Area',    2),
    (1, 'Workshop Block',           2),
    (1, 'Hostel Block',             2);

-- Level 3: Spots  (parent = building ids 2-8)
INSERT INTO area_master (parent_id, area_name, area_lvl) VALUES
    -- A Block spots
    (2, 'A-101 Classroom',      3),
    (2, 'A-102 Classroom',      3),
    (2, 'A-201 Classroom',      3),
    (2, 'A-Block Corridor',     3),
    (2, 'A-Block Staircase',    3),
    -- B Block spots
    (3, 'Computer Lab 1',       3),
    (3, 'Computer Lab 2',       3),
    (3, 'Electronics Lab',      3),
    (3, 'B-Block Corridor',     3),
    -- C Block spots
    (4, 'Principal Office',     3),
    (4, 'Admin Office',         3),
    (4, 'Conference Room',      3),
    -- Library spots
    (5, 'Reading Hall',         3),
    (5, 'Digital Library',      3),
    -- Canteen spots
    (6, 'Main Canteen',         3),
    (6, 'Open Seating Area',    3),
    -- Workshop spots
    (7, 'Mechanical Workshop',  3),
    (7, 'Civil Workshop',       3),
    -- Hostel spots
    (8, 'Hostel Room Wing A',   3),
    (8, 'Hostel Common Room',   3);


-- Users  (passwords are bcrypt of 'Admin@123', 'Staff@123', 'User@123')
INSERT INTO users (role_id, full_name, email, phone, pwd_hash) VALUES
    (1, 'Prof. C. A. Vyas',     'admin@gec.edu',    '9000000001',
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uHi56CRi.'),
    (2, 'Rajesh Mehta',         'staff1@gec.edu',   '9000000002',
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uHi56CRi.'),
    (2, 'Sneha Patel',          'staff2@gec.edu',   '9000000003',
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uHi56CRi.'),
    (3, 'Arjun Shah',           'user1@gec.edu',    '9000000004',
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uHi56CRi.'),
    (3, 'Priya Desai',          'user2@gec.edu',    '9000000005',
        '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uHi56CRi.');


-- ============================================================
-- Sample complaints — covers ALL demo scenarios:
--   Submitted, Verified, Assigned, In Progress,
--   Resolved, Closed, Reopened, Escalated,
--   SLA breached, duplicate, reopen pending, feedback
-- ============================================================
INSERT INTO complaints
    (cmplt_code, usr_id, cat_id, area_id, exact_loc, title, description,
     priority, status_id, SLA_response_dl, SLA_resolve_dl,
     is_escalated, is_duplicate, parent_cmplt_id,
     reopen_requested, reopen_approved, submitted_at, closed_at)
VALUES

-- 1. Resolved — has feedback + timeline history
(
    'EL-2025-00001', 4, 1, 9,
    'Near main entrance door, left side',
    'Street light not working outside A-101',
    'The tube light outside classroom A-101 has been non-functional for 3 days causing difficulty during evening classes.',
    'high', 5,
    DATE_ADD('2025-04-01 09:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-01 09:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-01 09:00:00', NULL
),

-- 2. Escalated + SLA breached (past deadline)
(
    'EL-2025-00002', 5, 3, 14,
    'Power socket row near window',
    'All power sockets dead in Computer Lab 1',
    'None of the power sockets on the window side of Computer Lab 1 are working. Cables checked — issue is upstream.',
    'critical', 8,
    DATE_ADD('2025-04-02 10:30:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-02 10:30:00', INTERVAL 54 HOUR),
    1, 0, NULL, 0, 0, '2025-04-02 10:30:00', NULL
),

-- 3. Verified (awaiting assignment)
(
    'EL-2025-00003', 4, 4, 12,
    'Entire ceiling row',
    'Flickering lights in A-Block Corridor',
    'Lights in the main corridor of A Block flicker constantly. Affects concentration and may indicate wiring issue.',
    'medium', 2,
    DATE_ADD('2025-04-03 08:15:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-03 08:15:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-03 08:15:00', NULL
),

-- 4. Submitted (just filed, not yet verified)
(
    'EL-2025-00004', 5, 2, 15,
    'Row of 4 tube lights near board',
    'Classroom lights not working in Computer Lab 2',
    'Four tube lights at the front of Computer Lab 2 are completely dead. Affecting visibility for students during lectures.',
    'high', 1,
    DATE_ADD('2025-04-05 10:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-05 10:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-05 10:00:00', NULL
),

-- 5. Assigned (verified and assigned to staff)
(
    'EL-2025-00005', 4, 5, 18,
    'Main panel box, right wall',
    'Short circuit hazard in B-Block Corridor',
    'Exposed wiring near the junction box in B-Block corridor is sparking. Immediate safety concern — risk of fire.',
    'critical', 3,
    DATE_ADD('2025-04-06 08:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-06 08:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-06 08:00:00', NULL
),

-- 6. In Progress
(
    'EL-2025-00006', 5, 7, 20,
    'Backup power outlet, left wall',
    'Generator not supplying power to Admin Office',
    'During the last power outage, the generator failed to supply power to the admin office. Critical UPS also inactive.',
    'high', 4,
    DATE_ADD('2025-04-07 09:30:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-07 09:30:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-07 09:30:00', NULL
),

-- 7. Closed (fully done — will have feedback record)
(
    'EL-2025-00007', 4, 1, 10,
    'Corner near window, third row',
    'Street light replacement needed in A-102',
    'The bulb in the street light near A-102 window corner has blown and needs replacement. Area is very dark at night.',
    'medium', 6,
    DATE_ADD('2025-03-15 10:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-03-15 10:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-03-15 10:00:00', '2025-03-17 14:30:00'
),

-- 8. Duplicate of complaint 4 (same area + category)
(
    'EL-2025-00008', 5, 2, 15,
    'Same row of tube lights near board',
    'Lights out in Computer Lab 2 (duplicate report)',
    'Reporting again as the lights in Computer Lab 2 are still not working. Same issue as previously reported.',
    'medium', 1,
    DATE_ADD('2025-04-06 14:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-06 14:00:00', INTERVAL 54 HOUR),
    0, 1, 4, 0, 0, '2025-04-06 14:00:00', NULL
),

-- 9. Reopened — reopen request PENDING supervisor approval (even-U demo)
(
    'EL-2025-00009', 4, 8, 21,
    'Distribution board, left side',
    'Electrical panel fault in Reading Hall',
    'The distribution board in the reading hall is making a buzzing noise and one MCB keeps tripping. Intermittent power cuts.',
    'high', 5,
    DATE_ADD('2025-03-20 09:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-03-20 09:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 1, 0, '2025-03-20 09:00:00', NULL
),

-- 10. SLA breached + In Progress (not escalated yet — for escalation demo)
(
    'EL-2025-00010', 5, 6, 16,
    'All sockets on north wall',
    'Power sockets not working in Electronics Lab',
    'All 12 power sockets on the north wall of the Electronics Lab are dead. Students cannot use equipment for practicals.',
    'critical', 4,
    DATE_ADD('2025-04-01 08:00:00', INTERVAL 6 HOUR),
    DATE_ADD('2025-04-01 08:00:00', INTERVAL 54 HOUR),
    0, 0, NULL, 0, 0, '2025-04-01 08:00:00', NULL
);


-- ── Complaint history (full audit trail) ─────────────────
INSERT INTO complaint_history
    (cmplt_id, changed_by, old_status_id, new_status_id, remark, changed_at)
VALUES
    -- EL-2025-00001 (Resolved)
    (1, 4, NULL, 1, 'Complaint submitted by user', '2025-04-01 09:00:00'),
    (1, 1, 1,    2, 'Verified on-site. Bulb replacement needed.', '2025-04-01 11:30:00'),
    (1, 1, 2,    3, 'Assigned to maintenance staff.', '2025-04-01 14:00:00'),
    (1, 2, 3,    4, 'Work in progress. Parts procured.', '2025-04-02 09:00:00'),
    (1, 2, 4,    5, 'Light replaced and tested. Issue resolved.', '2025-04-02 16:00:00'),

    -- EL-2025-00002 (Escalated)
    (2, 5, NULL, 1, 'Complaint submitted by user', '2025-04-02 10:30:00'),
    (2, 1, 1,    2, 'Verified. MCB tripped in panel.', '2025-04-02 12:00:00'),
    (2, 1, 2,    8, 'Escalated due to safety risk — short circuit risk.', '2025-04-02 14:00:00'),

    -- EL-2025-00003 (Verified)
    (3, 4, NULL, 1, 'Complaint submitted by user', '2025-04-03 08:15:00'),
    (3, 1, 1,    2, 'Verified. Wiring inspection scheduled.', '2025-04-03 10:00:00'),

    -- EL-2025-00004 (Submitted)
    (4, 5, NULL, 1, 'Complaint submitted by user', '2025-04-05 10:00:00'),

    -- EL-2025-00005 (Assigned)
    (5, 4, NULL, 1, 'Complaint submitted by user', '2025-04-06 08:00:00'),
    (5, 1, 1,    2, 'Safety hazard verified. Priority assignment.', '2025-04-06 09:00:00'),
    (5, 1, 2,    3, 'Assigned to Sneha Patel — urgent job.', '2025-04-06 09:30:00'),

    -- EL-2025-00006 (In Progress)
    (6, 5, NULL, 1, 'Complaint submitted by user', '2025-04-07 09:30:00'),
    (6, 1, 1,    2, 'Verified. Generator engineer called.', '2025-04-07 10:30:00'),
    (6, 1, 2,    3, 'Assigned to Rajesh Mehta.', '2025-04-07 11:00:00'),
    (6, 2, 3,    4, 'Opened generator panel. Parts ordered.', '2025-04-07 14:00:00'),

    -- EL-2025-00007 (Closed)
    (7, 4, NULL, 1, 'Complaint submitted by user', '2025-03-15 10:00:00'),
    (7, 1, 1,    2, 'Verified. Routine bulb replacement.', '2025-03-15 12:00:00'),
    (7, 1, 2,    3, 'Assigned to Rajesh Mehta.', '2025-03-15 14:00:00'),
    (7, 2, 3,    4, 'Replacement in progress.', '2025-03-16 09:00:00'),
    (7, 2, 4,    5, 'Bulb replaced and tested OK.', '2025-03-16 15:00:00'),
    (7, 1, 5,    6, 'Complainant confirmed fix. Closing ticket.', '2025-03-17 14:30:00'),

    -- EL-2025-00008 (Duplicate submitted)
    (8, 5, NULL, 1, 'Complaint submitted by user', '2025-04-06 14:00:00'),

    -- EL-2025-00009 (Reopen pending — even-U demo)
    (9, 4, NULL, 1, 'Complaint submitted by user', '2025-03-20 09:00:00'),
    (9, 1, 1,    2, 'Verified. Panel inspection done.', '2025-03-20 11:00:00'),
    (9, 1, 2,    3, 'Assigned to Sneha Patel.', '2025-03-20 13:00:00'),
    (9, 3, 3,    4, 'Tightened loose connections.', '2025-03-21 10:00:00'),
    (9, 3, 4,    5, 'Panel stable. Issue resolved.', '2025-03-22 09:00:00'),
    (9, 4, 5,    5, 'Reopen requested by complainant. Reason: Buzzing noise returned after 2 days. Panel still tripping.', '2025-03-24 10:00:00'),

    -- EL-2025-00010 (SLA breached, In Progress)
    (10, 5, NULL, 1, 'Complaint submitted by user', '2025-04-01 08:00:00'),
    (10, 1, 1,    2, 'Verified. Multiple socket failure.', '2025-04-01 10:00:00'),
    (10, 1, 2,    3, 'Assigned to Rajesh Mehta.', '2025-04-01 12:00:00'),
    (10, 2, 3,    4, 'Checked wiring. Awaiting replacement parts.', '2025-04-02 09:00:00');


-- ── Assignments ───────────────────────────────────────────
INSERT INTO assignments (cmplt_id, staff_id, assigned_by, assigned_at, is_active, note) VALUES
    (1, 2, 1, '2025-04-01 14:00:00', 1, 'Handle bulb and tube light replacements'),
    (2, 3, 1, '2025-04-02 14:00:00', 1, 'Check MCB panel in B Block — priority job'),
    (3, 2, 1, '2025-04-03 10:00:00', 0, 'Inspect A-Block corridor wiring'),
    (5, 3, 1, '2025-04-06 09:30:00', 1, 'Urgent — exposed wiring safety hazard'),
    (6, 2, 1, '2025-04-07 11:00:00', 1, 'Generator fault in admin block'),
    (7, 2, 1, '2025-03-15 14:00:00', 1, 'Routine bulb replacement'),
    (9, 3, 1, '2025-03-20 13:00:00', 1, 'Electrical panel inspection'),
    (10, 2, 1, '2025-04-01 12:00:00', 1, 'Multiple socket failure — Electronics Lab');


-- ── Feedback (for closed complaint EL-2025-00007) ────────
INSERT INTO feedback (cmplt_id, given_by, rating, comments, submitted_at) VALUES
    (7, 4, 4, 'Fixed quickly and staff was helpful. Lights work fine now.', '2025-03-18 10:00:00');


-- (history and assignments included in seed block above)


-- ============================================================
--  END OF SCHEMA
-- ============================================================
