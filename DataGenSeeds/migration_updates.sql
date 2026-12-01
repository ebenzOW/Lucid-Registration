-- ============================================================================
-- Lucid University Consolidated Migration Updates
-- (Idempotent, MariaDB 10.4+ & MySQL 8+ Compatible)
-- Consolidates legacy schema updates + December 2026 feature, polish,
-- roster rebalance, and demo-ready calendar migrations in dependency order.
-- ============================================================================

-- 1. Safely add ENROLLMENT.Midterm_Grade
SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ENROLLMENT' AND COLUMN_NAME = 'Midterm_Grade'
);
SET @sql = IF(@col_exists = 0, 'ALTER TABLE ENROLLMENT ADD COLUMN Midterm_Grade VARCHAR(5) NULL DEFAULT NULL AFTER Student_ID', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Safely add ENROLLMENT.Final_Grade
SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ENROLLMENT' AND COLUMN_NAME = 'Final_Grade'
);
SET @sql = IF(@col_exists = 0, 'ALTER TABLE ENROLLMENT ADD COLUMN Final_Grade VARCHAR(5) NULL DEFAULT NULL AFTER Midterm_Grade', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Safely add MAJORS.Program_Level & MINORS.Program_Level and backfill levels
SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'MAJORS' AND COLUMN_NAME = 'Program_Level'
);
SET @sql = IF(@col_exists = 0, "ALTER TABLE MAJORS ADD COLUMN Program_Level ENUM('Undergraduate', 'Graduate', 'Ph.D.') NOT NULL DEFAULT 'Undergraduate' AFTER Major_Name", 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'MINORS' AND COLUMN_NAME = 'Program_Level'
);
SET @sql = IF(@col_exists = 0, "ALTER TABLE MINORS ADD COLUMN Program_Level ENUM('Undergraduate', 'Graduate', 'Ph.D.') NOT NULL DEFAULT 'Undergraduate' AFTER Minor_Name", 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE MAJORS SET Program_Level = 'Ph.D.'
WHERE Major_Name LIKE '%Ph.D.%' OR Major_Name LIKE '%Doctor%';

UPDATE MAJORS SET Program_Level = 'Graduate'
WHERE Program_Level = 'Undergraduate'
  AND (Major_Name LIKE '%M.S.%' OR Major_Name LIKE '%M.A.%' OR Major_Name LIKE '%M.F.A.%' OR Major_Name LIKE '%Master%');

-- 4. COURSE_SECTIONS index polish (allow reusing cancelled section room/faculty slots)
--    Ensure supporting non-unique lookup indexes exist before dropping legacy UNIQUE constraints.
SET @idx_room_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'COURSE_SECTIONS'
      AND INDEX_NAME = 'idx_cs_sem_room_slot'
);
SET @sql = IF(
    @idx_room_exists = 0,
    'ALTER TABLE COURSE_SECTIONS ADD INDEX idx_cs_sem_room_slot (Semester_ID, Room_ID, Time_Slot_ID)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_fac_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'COURSE_SECTIONS'
      AND INDEX_NAME = 'idx_cs_sem_fac_slot'
);
SET @sql = IF(
    @idx_fac_exists = 0,
    'ALTER TABLE COURSE_SECTIONS ADD INDEX idx_cs_sem_fac_slot (Semester_ID, Faculty_ID, Time_Slot_ID)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @uq_room_index = (
    SELECT INDEX_NAME
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'COURSE_SECTIONS'
      AND NON_UNIQUE = 0
      AND INDEX_NAME <> 'PRIMARY'
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') = 'Semester_ID,Room_ID,Time_Slot_ID'
    LIMIT 1
);
SET @sql = IF(
    @uq_room_index IS NOT NULL,
    CONCAT('ALTER TABLE COURSE_SECTIONS DROP INDEX `', REPLACE(@uq_room_index, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @uq_fac_index = (
    SELECT INDEX_NAME
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'COURSE_SECTIONS'
      AND NON_UNIQUE = 0
      AND INDEX_NAME <> 'PRIMARY'
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') = 'Semester_ID,Faculty_ID,Time_Slot_ID'
    LIMIT 1
);
SET @sql = IF(
    @uq_fac_index IS NOT NULL,
    CONCAT('ALTER TABLE COURSE_SECTIONS DROP INDEX `', REPLACE(@uq_fac_index, '`', '``'), '`'),
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Update Past Semester Section Statuses to 'Past'
UPDATE COURSE_SECTIONS cs
JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
SET cs.Status = 'Past'
WHERE (s.End_Date < CURRENT_DATE() OR cs.Semester_ID < 202608)
  AND COALESCE(cs.Status, 'Active') = 'Active';

-- 6. Ensure ATTENDANCE table exists
CREATE TABLE IF NOT EXISTS ATTENDANCE (
    CRN INT NOT NULL,
    Student_ID INT NOT NULL,
    Class_Date DATE NOT NULL,
    Status ENUM('Present', 'Absent') NOT NULL DEFAULT 'Absent',
    Recorded_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (CRN, Student_ID, Class_Date),
    FOREIGN KEY (CRN, Student_ID) REFERENCES ENROLLMENT(CRN, Student_ID) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 7. Ensure PROFILE_CHANGE_REQUESTS table exists
CREATE TABLE IF NOT EXISTS PROFILE_CHANGE_REQUESTS (
    Request_ID INT NOT NULL AUTO_INCREMENT,
    User_ID INT NOT NULL,
    Req_FName VARCHAR(50) NOT NULL,
    Req_MName VARCHAR(50),
    Req_LName VARCHAR(50) NOT NULL,
    Req_Gender VARCHAR(15),
    Req_DOB DATE,
    Req_PhoneNo VARCHAR(15),
    Req_Street_No VARCHAR(10),
    Req_Street_Name VARCHAR(50),
    Req_City VARCHAR(50),
    Req_State VARCHAR(20),
    Req_Country VARCHAR(50),
    Req_Zip_Code VARCHAR(15),
    Request_Reason VARCHAR(255),
    Request_Status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    Requested_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Reviewed_By INT,
    Reviewed_At DATETIME,
    Admin_Notes VARCHAR(255),
    PRIMARY KEY (Request_ID),
    FOREIGN KEY (User_ID) REFERENCES USER(User_ID) ON DELETE CASCADE,
    FOREIGN KEY (Reviewed_By) REFERENCES ADMIN(Admin_ID) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 8. Ensure ADMIN_ACTIVITY_LOG table exists
CREATE TABLE IF NOT EXISTS ADMIN_ACTIVITY_LOG (
    Activity_ID INT NOT NULL AUTO_INCREMENT,
    Admin_ID INT NOT NULL,
    Target_Entity VARCHAR(40) NOT NULL,
    Target_ID VARCHAR(50) NOT NULL,
    Action_Type VARCHAR(40) NOT NULL,
    Details VARCHAR(255) NOT NULL,
    Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Activity_ID),
    INDEX idx_admin_activity_created (Created_At),
    INDEX idx_admin_activity_entity (Target_Entity),
    FOREIGN KEY (Admin_ID) REFERENCES ADMIN(Admin_ID)
) ENGINE=InnoDB;

-- 9. Ensure STUDENT_ENROLLMENT_NOTICES exists and includes 'Grade Changed'
CREATE TABLE IF NOT EXISTS STUDENT_ENROLLMENT_NOTICES (
    Notice_ID INT NOT NULL AUTO_INCREMENT,
    Student_ID INT NOT NULL,
    Admin_ID INT NULL,
    CRN INT NOT NULL,
    Action_Type ENUM('Added', 'Dropped', 'Section Cancelled', 'Grade Changed') NOT NULL,
    Reason VARCHAR(255) NULL,
    Is_Read TINYINT(1) NOT NULL DEFAULT 0,
    Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Notice_ID),
    INDEX idx_student_notices_unread (Student_ID, Is_Read, Created_At),
    INDEX idx_student_notices_crn (CRN),
    FOREIGN KEY (Student_ID) REFERENCES STUDENT(Student_ID) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (Admin_ID) REFERENCES ADMIN(Admin_ID) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (CRN) REFERENCES COURSE_SECTIONS(CRN) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

ALTER TABLE STUDENT_ENROLLMENT_NOTICES
MODIFY Action_Type ENUM('Added', 'Dropped', 'Section Cancelled', 'Grade Changed') NOT NULL;

-- 10. Ensure GRADE_CHANGE_REQUESTS table exists
CREATE TABLE IF NOT EXISTS GRADE_CHANGE_REQUESTS (
    Request_ID INT NOT NULL AUTO_INCREMENT,
    CRN INT NOT NULL,
    Student_ID INT NOT NULL,
    Faculty_ID INT NOT NULL,
    Grade_Type ENUM('Midterm', 'Final') NOT NULL,
    Old_Grade VARCHAR(2) NULL DEFAULT NULL,
    Requested_Grade VARCHAR(2) NOT NULL,
    Request_Reason VARCHAR(255) NOT NULL,
    Request_Status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    Requested_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Reviewed_By INT NULL DEFAULT NULL,
    Reviewed_At DATETIME NULL DEFAULT NULL,
    Admin_Notes VARCHAR(255) NULL DEFAULT NULL,
    PRIMARY KEY (Request_ID),
    INDEX idx_gcr_status_requested (Request_Status, Requested_At),
    INDEX idx_gcr_faculty_crn (Faculty_ID, CRN),
    INDEX idx_gcr_student (Student_ID),
    FOREIGN KEY (CRN) REFERENCES COURSE_SECTIONS(CRN) ON DELETE CASCADE,
    FOREIGN KEY (Student_ID) REFERENCES STUDENT(Student_ID) ON DELETE CASCADE,
    FOREIGN KEY (Faculty_ID) REFERENCES FACULTY(Faculty_ID) ON DELETE CASCADE,
    FOREIGN KEY (Reviewed_By) REFERENCES ADMIN(Admin_ID) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 11. Safely add & enforce DEPARTMENT.Course_Prefix
SET @col_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'DEPARTMENT'
      AND COLUMN_NAME = 'Course_Prefix'
);
SET @sql = IF(
    @col_exists = 0,
    'ALTER TABLE DEPARTMENT ADD COLUMN Course_Prefix VARCHAR(5) NULL AFTER Department_Name',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE DEPARTMENT d
JOIN (
    SELECT Department_ID, UPPER(REGEXP_REPLACE(MIN(Course_ID), '[0-9].*$', '')) AS derived_prefix
    FROM COURSES
    GROUP BY Department_ID
) cp ON cp.Department_ID = d.Department_ID
SET d.Course_Prefix = cp.derived_prefix
WHERE (d.Course_Prefix IS NULL OR TRIM(d.Course_Prefix) = '')
  AND cp.derived_prefix IS NOT NULL
  AND cp.derived_prefix <> '';

UPDATE DEPARTMENT
SET Course_Prefix = CASE Department_Name
    WHEN 'Computer Science' THEN 'CS'
    WHEN 'Physics' THEN 'PX'
    WHEN 'English' THEN 'EN'
    WHEN 'Psychology' THEN 'PS'
    WHEN 'Mathematics' THEN 'MA'
    WHEN 'History' THEN 'HI'
    WHEN 'Economics' THEN 'EC'
    WHEN 'Philosophy' THEN 'PH'
    WHEN 'Engineering' THEN 'EG'
    WHEN 'Biology' THEN 'BO'
    WHEN 'Art' THEN 'AT'
    WHEN 'Astronomy' THEN 'AS'
    ELSE UPPER(LEFT(REGEXP_REPLACE(Department_Name, '[^A-Za-z]', ''), 3))
END
WHERE Course_Prefix IS NULL OR TRIM(Course_Prefix) = '';

ALTER TABLE DEPARTMENT MODIFY Course_Prefix VARCHAR(5) NOT NULL;

SET @uniq_exists = (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'DEPARTMENT'
      AND COLUMN_NAME = 'Course_Prefix'
      AND NON_UNIQUE = 0
);
SET @sql = IF(
    @uniq_exists = 0,
    'ALTER TABLE DEPARTMENT ADD UNIQUE KEY uq_department_course_prefix (Course_Prefix)',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 12. Strip Attached Student IDs from Ph.D. / Graduate Thesis Titles
UPDATE GRADUATE_STUDENT
SET Thesis = TRIM(REGEXP_REPLACE(Thesis, '(\\s*[-–:|#\\[]*\\s*(?:ID\\s*)?\\(?#?[0-9]{5,7}\\)?\\]?)\\s*$', ''))
WHERE Thesis IS NOT NULL AND Thesis REGEXP '[0-9]{5,7}';

-- Step 13 (Fixed)
UPDATE DEPARTMENT_ROSTER dr
JOIN (
    SELECT Faculty_ID, ROUND(100.0 / NULLIF(COUNT(*), 0), 2) AS Balanced_Pct
    FROM DEPARTMENT_ROSTER
    GROUP BY Faculty_ID
) b ON dr.Faculty_ID = b.Faculty_ID
SET dr.Percent_Time = b.Balanced_Pct
WHERE b.Balanced_Pct IS NOT NULL
  AND dr.Percent_Time <> b.Balanced_Pct;

-- Step 14 (Demo-ready Fall 2026 & Spring 2027 dates)
UPDATE SEMESTER
SET Start_Date = '2026-08-31',
    End_Date   = '2026-12-21'
WHERE Semester_ID = 202608;

INSERT INTO INFORMATION_RELATION (
    Semester_ID, Last_Day_Of_Registration, Last_Day_Of_Dropping_Course,
    Date_Of_Midterm_Grade_Recording, Date_Of_Final_Grades_Recording
)
SELECT 202608, '2026-09-07', '2026-09-21', '2026-10-15', '2026-12-21'
FROM SEMESTER WHERE Semester_ID = 202608
ON DUPLICATE KEY UPDATE
    Last_Day_Of_Registration        = '2026-09-07',
    Last_Day_Of_Dropping_Course     = '2026-09-21',
    Date_Of_Midterm_Grade_Recording = '2026-10-15',
    Date_Of_Final_Grades_Recording  = '2026-12-21';

UPDATE SEMESTER
SET Start_Date = '2027-01-25',
    End_Date   = '2027-05-20'
WHERE Semester_ID = 202701;

INSERT INTO INFORMATION_RELATION (
    Semester_ID, Last_Day_Of_Registration, Last_Day_Of_Dropping_Course,
    Date_Of_Midterm_Grade_Recording, Date_Of_Final_Grades_Recording
)
SELECT 202701, '2027-02-01', '2027-02-15', '2027-03-15', '2027-05-20'
FROM SEMESTER WHERE Semester_ID = 202701
ON DUPLICATE KEY UPDATE
    Last_Day_Of_Registration        = '2027-02-01',
    Last_Day_Of_Dropping_Course     = '2027-02-15',
    Date_Of_Midterm_Grade_Recording = '2027-03-15',
    Date_Of_Final_Grades_Recording  = '2027-05-20';

UPDATE INFORMATION_RELATION ir
JOIN SEMESTER s ON ir.Semester_ID = s.Semester_ID
SET ir.Date_Of_Final_Grades_Recording = s.End_Date
WHERE s.End_Date >= CURRENT_DATE()
  AND ir.Date_Of_Final_Grades_Recording > s.End_Date;

-- Step 15 (Enforce C- floor)
UPDATE MAJOR_REQUIREMENTS
SET Min_Grade = 'C-'
WHERE UPPER(TRIM(Min_Grade)) IN ('D+', 'D', 'F');

UPDATE MINOR_REQUIREMENTS
SET Min_Grade = 'C-'
WHERE UPPER(TRIM(Min_Grade)) IN ('D+', 'D', 'F');