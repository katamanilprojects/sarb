# Skill-Oriented / Skill Enhancement Courses (SEC) Evaluation Architecture

## 1. Academic Regulation Basis
Under JNTUACEA Academic Regulations (R20, R23, R26):
* **Course Total:** 100 Marks.
* **Continuous Internal Assessment (CIA / Sessional):** 30 Marks.
* **Semester End Examination (SEE):** 70 Marks (conducted following practical/lab examination pattern with internal teacher and external expert).
* **Regulation Rule:** 
  > *"Day-to-day work in the class / laboratory shall be evaluated for 30 marks by the concerned teacher based on the regularity/assignments/viva/mid semester test."*

---

## 2. Agreed System Workflow: "Overall Only" (Matching Project Pattern)

Just like `project` in `facciamarks.php`:
1. **No "Detailed" components:** Skill courses do not require building mid questions or question-wise Bloom's mappings in `facciacomp.php`.
2. **Only "Overall" marks entry:** A single entry for the final 30 sessional marks per student.
3. **No extra styling or custom banners:** Matches standard JNTUACEA portal layout (`card-header`, `table table-bordered`, standard bootstrap buttons).

---

## 3. Screen Layout & Wireframes

### A. In `facciamarks.php` (Main Router Dashboard)
```
+-----------------------------------------------------------------------------------------+
| Assessment          | Status    | Marks (Overall)                    | Attachments      |
+---------------------+-----------+------------------------------------+------------------+
| Internal Assessment | Not Added | [Add] (Green btn -> facaddsecmarks)| [Attachments]    |
|                     | / Added   | [View] (Info btn -> facviewsecmarks| (Primary btn)    |
+-----------------------------------------------------------------------------------------+
```

### B. In `facaddsecmarks.php` (Adding Marks)
* **Card Header 1:** `Adding Continuous Internal Assessment (Skill Oriented Course) Marks - 1`
* **Card Header 2:** `Subject : <Name> (<Code>)`
* **Table:**
  ```
  +-------------------------------------+-----------------------+
  | Adm. No.                            | CIA Marks             |
  | Student Name                        | (Max 30)              |
  +-------------------------------------+-----------------------+
  | 23011A0501                          | [  28.0  ]            |
  | Student Name                        |                       |
  +-------------------------------------+-----------------------+
  ```
* **Buttons:**
  * Left: `[Validate & Submit Marks]` (btn-primary)
  * Right: `[Save without Submitting]` (btn-secondary)
* **Card Footer:**
  Standard note:
  > The **"Submit"** button will finalize and lock your marks submission.  
  > The **"Save without Submitting"** button will save your progress temporarily and you can continue later.

### C. In `facviewsecmarks.php` (Viewing Marks)
* **Card Header 1:** `Viewing Continuous Internal Assessment (Skill Oriented Course) Marks - 1`
* **Card Header 2:** `Subject : <Name> (<Code>)`
* **Table:**
  ```
  +-------------------------------------+-----------------------+
  | Adm. No.                            | CIA Marks             |
  | Student Name                        | (Max 30)              |
  +-------------------------------------+-----------------------+
  | 23011A0501                          | 28.0                  |
  | Student Name                        |                       |
  +-------------------------------------+-----------------------+
  ```

---

## 4. Database Storage & Calculations
* **Database Table:** `uglab_internal_assessment_marks`
  * `student_id`: Student ID
  * `subject_id`: Subject ID
  * `assessment_number`: 1
  * `day_to_day_marks`: Single final mark (0 to 30.00)
  * `internal_test_marks`: 0.00
* **Draft Table:** `temp_uglab_internal_assessment_marks`
* **Calculation Engine (`CiaCalculator.php`):**
  * Scheme kind: `UG_SEC`
  * Assessment required: `[1]`
  * Maximum: `30`
  * Rounding: `NEAREST_INTEGER`
