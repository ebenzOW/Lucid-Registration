-- ============================================================================
-- Lucid University: Backfill Missing Recent Attendance (Demo Prep)
-- Idempotent, cross-compatible with MariaDB 10.4+ and MySQL 8.0+
-- Populates missing ATTENDANCE records from each active current semester's
-- Start_Date strictly through yesterday (DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY)),
-- leaving CURRENT_DATE() (e.g., Tue Dec 1, 2026) untouched for live demo use.
-- ============================================================================

INSERT IGNORE INTO ATTENDANCE (CRN, Student_ID, Class_Date, Status, Recorded_At)
WITH RECURSIVE active_bounds AS (
    SELECT MIN(s.Start_Date) AS min_start
    FROM SEMESTER s
    WHERE s.Start_Date <= CURRENT_DATE()
      AND s.End_Date >= CURRENT_DATE()
),
calendar AS (
    SELECT min_start AS d_date
    FROM active_bounds
    WHERE min_start IS NOT NULL
      AND min_start <= DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY)
    UNION ALL
    SELECT DATE_ADD(d_date, INTERVAL 1 DAY)
    FROM calendar
    WHERE d_date < DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY)
)
SELECT
    e.CRN,
    e.Student_ID,
    c.d_date AS Class_Date,
    CASE
        WHEN MOD(e.Student_ID * 13 + e.CRN * 7 + DATEDIFF(c.d_date, s.Start_Date), 100) < 15 THEN 'Absent'
        ELSE 'Present'
    END AS Status,
    TIMESTAMP(c.d_date, p.Start_Time) AS Recorded_At
FROM ENROLLMENT e
JOIN COURSE_SECTIONS cs ON e.CRN = cs.CRN
JOIN SEMESTER s ON cs.Semester_ID = s.Semester_ID
JOIN TIME_SLOT ts ON cs.Time_Slot_ID = ts.Time_Slot_ID
JOIN TIME_SLOT_DAY tsd ON ts.Time_Slot_ID = tsd.Time_Slot_ID
JOIN DAY d ON tsd.Day_ID = d.Day_ID
JOIN PERIOD p ON ts.Period_ID = p.Period_ID
JOIN calendar c
  ON c.d_date BETWEEN s.Start_Date AND DATE_SUB(CURRENT_DATE(), INTERVAL 1 DAY)
 AND DAYNAME(c.d_date) = d.Weekday
WHERE s.Start_Date <= CURRENT_DATE()
  AND s.End_Date >= CURRENT_DATE()
  AND COALESCE(cs.Status, 'Active') <> 'Cancelled';
