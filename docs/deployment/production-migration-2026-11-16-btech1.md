# Production Database Upgrade Guide — November 16, 2026

**Subject:** BTech1 Decommissioning, Cohort Relinking & Full Academic Structure Cloning  
**Primary Migration Tool:** `tools/migrate_btech1_production.php`  
**Target Environments:** PHP 8.1+ with PDO MySQL / MariaDB  

---

## 1. Overview & Architecture

Earlier, 1st-year students from various disciplines were placed under a pseudo-department called **`BTech1`** (`departments.id = 7`, `classes.id = 9`). Migrating this properly requires much more than a simple class ID update:

1. **Teaching Diary (Lecture Logs)**: The faculty member taught 35 hours to the grouped cohort. Each branch class must have its own complete copy of these 35 lecture logs (date, hour, topic covered, lesson plan link).
2. **Internal Assessments (CIA-1 & CIA-2)**: Assessment metadata and question paper attachments must exist for each branch subject.
3. **Components & Questions**: The 6 assessment components (Descriptive, Quiz, Assignment) and 54 questions per offering must be replicated per branch.
4. **Question-Wise Student Marks (`student_marks`)**: All 3,510 individual question marks must be mapped to each student's branch-specific question IDs.
5. **Finalized Internal Marks (`internal_assessment_marks`)**: All 130 consolidated student marks must be relinked.
6. **Course Outcomes & PO Matrices**: The 5 Course Outcomes must be cloned and linked to each engineering branch's real R23 Program Outcomes in `po_pso`.
7. **Attendance & Feedback**: All 2,005 attendance rows and 386 student feedback responses must be preserved.

To ensure 100% data integrity and avoid foreign key constraint errors or orphan records, the migration is executed via **`tools/migrate_btech1_production.php`**.

---

## 2. Production Execution Steps

### Step 1: Full Production Database Backup
Before executing the script, take a full compressed database dump:
```bash
mysqldump -u <prod_user> -p --single-transaction --routines --triggers <prod_db_name> > prod_backup_before_btech1_$(date +%F_%T).sql
```

### Step 2: Run Non-Destructive Dry-Run Check
```bash
php tools/migrate_btech1_production.php --dry-run
```
*Validates that all preflight counts match (65 students, 2,005 attendance, 35 diary logs, 54 questions, 3,510 question marks, 130 finalized marks, 386 feedbacks) without modifying any data.*

### Step 3: Run Live Migration
```bash
php tools/migrate_btech1_production.php
```
*Automatically creates a JSON snapshot backup in `storage/migration_backups/`, executes the 13 staged migration steps inside a single atomic transaction, verifies all post-migration record counts, and registers the ledger in `schema_migrations`.*

---

## 3. Staged Migration Pipeline

```mermaid
flowchart TD
    S1["1. Create Branch Classes<br/>CIVIL, EEE, ME, ECE, CSE, CHE"] --> S2["2. Ensure Curriculum Subjects<br/>Find/link 23A15101 per branch"]
    S2 --> S3["3. Load Real Branch POs<br/>Load R23 PO1..PO12 from po_pso"]
    S3 --> S4["4. Create Branch Subjects<br/>Create LAC subjects & map faculty 3"]
    S4 --> S5["5. Clone COs & Map to Real POs<br/>5 COs per branch + 28 CO-PO weights"]
    S5 --> S6["6. Relink Students<br/>65 students mapped to branch classes & student_sub"]
    S6 --> S7["7. Relink Attendance & Clone Diary<br/>2,005 attendance rows + 35 diary logs cloned to each branch (105 total)"]
    S7 --> S8["8. Replicate CIA Metadata & Attachments<br/>CIA-1 & CIA-2 metadata + 6 attachments duplicated per branch (18 total)"]
    S8 --> S9["9. Replicate Components & Questions<br/>6 components + 54 questions per branch (162 total) + Q-CO links"]
    S9 --> S10["10. Relink Question Marks<br/>3,510 student_marks mapped to new branch question IDs"]
    S10 --> S11["11. Relink Finalized Marks<br/>130 internal_assessment_marks relinked to branch subjects"]
    S11 --> S12["12. Relink Feedbacks<br/>386 feedbacks (Faculty, CES, Student CO) updated"]
    S12 --> S13["13. Strict Assertions & Safe Cleanup<br/>Verify all counts 100%, then safely purge legacy BTech1 entities in reverse FK order"]
```

---

## 4. Post-Migration Verification Queries

Run these queries in phpMyAdmin or the MySQL shell to confirm zero data loss:

### Query 1: Verify Zero Legacy BTech1 Entities Remain
```sql
SELECT 
  (SELECT COUNT(*) FROM departments WHERE dept_shortname = 'BTech1' OR id = 7) AS btech1_dept,
  (SELECT COUNT(*) FROM users WHERE username = 'hod@btech1') AS btech1_user,
  (SELECT COUNT(*) FROM specialization WHERE id IN (7,8,9,10,11,12)) AS fake_specs,
  (SELECT COUNT(*) FROM classes WHERE id IN (9,18,19,20,21,22)) AS legacy_classes,
  (SELECT COUNT(*) FROM subjects WHERE id = 10) AS legacy_sub_10;
```
*Expected Output: All columns must return `0`.*

### Query 2: Verify Departmental Distribution of Students & Subjects
```sql
SELECT c.id, c.classname, d.dept_shortname, COUNT(DISTINCT s.id) AS students, COUNT(DISTINCT sub.id) AS subjects
FROM classes c
JOIN specialization sp ON c.spec_id = sp.id
JOIN departments d ON sp.dept_id = d.id
LEFT JOIN students s ON c.id = s.class_id
LEFT JOIN subjects sub ON c.id = sub.class_id AND sub.subcode = '23A15101'
WHERE c.acad_year = '2024-2025' AND c.yearsem = 'I Yr - I Sem'
GROUP BY c.id ORDER BY c.id;
```
*Expected Output:*
- EEE: 20 students, 1 subject
- ECE: 20 students, 1 subject
- CSE: 25 students, 1 subject
- Total Students: **65**

### Query 3: Verify Attendance, Diary, and Marks Across Branch Subjects
```sql
SELECT s.id AS sub_id, c.classname, d.dept_shortname,
  (SELECT COUNT(*) FROM attendance WHERE sub_id = s.id) AS attendance_count,
  (SELECT COUNT(*) FROM diary WHERE sub_id = s.id) AS diary_count,
  (SELECT COUNT(*) FROM internal_assessment_marks WHERE subject_id = s.id) AS total_marks_count,
  (SELECT COUNT(*) FROM student_marks sm JOIN assessment_questions aq ON sm.question_id = aq.id JOIN assessment_components ac ON aq.component_id = ac.id JOIN internal_assessments ia ON ac.assessment_id = ia.id WHERE ia.sub_id = s.id) AS question_marks_count
FROM subjects s
JOIN classes c ON s.class_id = c.id
JOIN specialization sp ON c.spec_id = sp.id
JOIN departments d ON sp.dept_id = d.id
WHERE s.subcode = '23A15101' AND c.acad_year = '2024-2025' AND c.yearsem = 'I Yr - I Sem';
```
*Expected Output:*
- EEE: 580 attendance, 35 diary logs, 40 total marks, 1,080 question marks
- ECE: 700 attendance, 35 diary logs, 40 total marks, 1,080 question marks
- CSE: 725 attendance, 35 diary logs, 50 total marks, 1,350 question marks
- **Totals**: 2,005 attendance, 105 diary logs, 130 total marks, 3,510 question marks.

---

## 5. Rollback Safety

The script operates inside an atomic database transaction. If any count differs by even 1 record or an error occurs at any step, the script immediately calls `$pdo->rollBack()` and leaves the database completely untouched. In addition, an exact JSON snapshot of all pre-migration records is stored in `storage/migration_backups/` before any write operations occur.
