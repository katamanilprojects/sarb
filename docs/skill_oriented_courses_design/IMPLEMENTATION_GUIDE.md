# Implementation Guide for Skill-Oriented Courses (Overall Only)

This guide documents the exact file additions and modifications needed once server files are restored.

---

## 1. File Changes Summary

| File | Status | Description |
| :--- | :--- | :--- |
| `jntuacea/facciamarks.php` | Modified | Add branch for SEC showing "Overall" only (matching `project` style). |
| `jntuacea/facaddsecmarks.php` | New File | Standard entry page with 1 mark column (Max 30) per student. |
| `jntuacea/facviewsecmarks.php` | New File | Standard view page with 1 mark column (Max 30). |
| `jntuacea/core/CiaCalculator.php` | Modified | Add `UG_SEC` kind mapping. |
| `jntuacea/core/CiaService.php` | Modified | Add `UG_SEC` mapping to `uglab_internal_assessment_marks`. |
| `jntuacea/core/VerifiedRegulations.php` | Modified | Add SEC scheme to verified definitions. |
| `jntuacea/generate_class_report.php` | Modified | Display single CIA (Max 30) column for SEC. |
| `jntuacea/services/EBluebookPDFService.php` | Modified | Display single CIA (Max 30) column in bluebook PDF. |
| `database/migrations/20261120_001_skill_enhancement_course_cia_scheme.sql` | Migration SQL | Database migration for `regulation_course_types` and `academic_settings`. |

---

## 2. Exact Code for Each File

### A. `jntuacea/facciamarks.php`
Replace the branch in `facciamarks.php` (around lines 145-200) with:

```php
} elseif (in_array(strtolower(trim($prg_res['sub_type'] ?? '')), ['skill', 'skill enhancement', 'skill oriented course'], true)) {
    $assessmentDetails[1] = $ciaObj->isUGLabInternalAssessmentAdded($selected_sub_id, 1);
?>
    <table class="table table-bordered">
        <thead>
            <tr>
                <th>Assessment</th>
                <th>Status</th>
                <th>Marks (Overall)</th>
                <th>Attachments</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Internal Assessment</td>
                <td><?php echo empty($assessmentDetails[1]) ? 'Not Added' : 'Added'; ?></td>
                <td>
                    <?php
                    if (empty($assessmentDetails[1])) {
                        echo "<a href='facaddsecmarks.php?sub_id={$selected_sub_id}&assessment_number=1' class='btn btn-success btn-sm'>Add</a>";
                    } else {
                        echo "<a href='facviewsecmarks.php?sub_id={$selected_sub_id}&assessment_number=1' class='btn btn-info btn-sm'>View</a>";
                    }
                    ?>
                </td>
                <td>
                    <?php echo "<a href='facciaattachments.php?sub_id={$selected_sub_id}&assessment_number=1' class='btn btn-primary btn-sm'>Attachments</a>"; ?>
                </td>
            </tr>
        </tbody>
    </table>
<?php
} elseif ($prg_res['sub_type'] == "dti") {
```

---

### B. `jntuacea/facaddsecmarks.php` (Standard Layout matching Project/Lab)
```php
<?php
require_once __DIR__ . '/bootstrap.php';

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
$page_title = "Edit";
require_once("faculty.class.php");
require_once("cia.class.php");
require_once __DIR__ . "/services/SettingsService.php";
require_once __DIR__ . "/services/FeatureManager.php";

\FeatureManager::requireAccess('MOD_CIA_MARKS');

$facultyObj = new Faculty();
$ciaObj = new CIA();

$maxCia = 30.0;

if (!empty($_POST['sub_id']) && !empty($_POST['assessment_number']) && !empty($_POST['secretcode']) && $_POST['secretcode'] == $_SESSION['secretcode'] && !empty($_POST['submit_action'])) {
    \FeatureManager::requireWriteAccess('MOD_CIA_MARKS');
    unset($_SESSION['secretcode']);
    $sub_id = (int)$_POST['sub_id'];
    $assessmentNumber = (int)$_POST['assessment_number'];
    $submitAction = $_POST["submit_action"];

    if ($submitAction == 'save') {
        foreach ($_POST['student_id'] as $index => $studentId) {
            $ciaObj->saveUGLabTempMarks($studentId, $sub_id, $assessmentNumber, $_POST['cia_marks'][$index], '0');
        }
        $_SESSION["succ"] = "CIA Marks Saved Temporarily";

    } elseif ($submitAction == 'submit') {
        $isValid = true;
        foreach ($_POST['student_id'] as $index => $studentId) {
            $m = $_POST['cia_marks'][$index];
            if ($m !== '' && (!is_numeric($m) || (float)$m < 0 || (float)$m > $maxCia)) {
                $_SESSION["err"] = "Invalid marks entered for one or more students. Please check and try again.";
                $isValid = false;
                break;
            }
        }
        if ($isValid) {
            foreach ($_POST['student_id'] as $index => $studentId) {
                $finalMark = $_POST['cia_marks'][$index] === '' ? 0.0 : (float)$_POST['cia_marks'][$index];
                $ciaObj->addUGLabInternalAssessmentMarks($studentId, $sub_id, $assessmentNumber, $finalMark, 0.0);
                $ciaObj->deleteUGLabTempMarks($studentId, $sub_id, $assessmentNumber);
            }
            $_SESSION["succ"] = "CIA Marks Successfully Added";
        }
    }
    header("Location: facciamarks.php");
    exit();
}

if (!empty($_GET['sub_id']) && !empty($_GET['assessment_number'])) {
    $sub_id = (int)$_GET['sub_id'];
    $assessmentNumber = (int)$_GET['assessment_number'];
    $subjectDetails = $facultyObj->getSubjectDetails($sub_id);
    $studentList = $facultyObj->getMappedStudents($sub_id);

    $tempMarks = $ciaObj->getUGLabTempMarks($sub_id, $assessmentNumber);
    foreach ($studentList as $key => $student) {
        if (!empty($tempMarks[$student['id']])) {
            $studentList[$key]['cia_marks'] = $tempMarks[$student['id']]['day_to_day_marks'];
        }
    }
    $_SESSION['secretcode'] = bin2hex(random_bytes(32));
} else {
    header("Location: facciamarks.php");
    exit();
}

require_once("facheader.php");
?>

<div class="container">
    <br />
    <div class="row">
        <div class="col-sm-12">
            <div class="card">
                <div class="card-header">
                    Adding Continuous Internal Assessment (Skill Oriented Course) Marks - <?php echo $assessmentNumber; ?>
                </div>
                <div class="card-header">
                    <strong>Subject :</strong> <?php echo $subjectDetails['data']['sub_fullname']; ?> (<?php echo $subjectDetails['data']['subcode']; ?>)
                </div>
                <div class="card-body">
                    <?= \FeatureManager::renderReadOnlyBanner('MOD_CIA_MARKS'); ?>
                    <form action="facaddsecmarks.php" method="post">
                        <input type="hidden" name="sub_id" value="<?php echo $sub_id; ?>">
                        <input type="hidden" name="assessment_number" value="<?php echo $assessmentNumber; ?>">
                        <table class="table table-bordered">
                            <thead>
                                <tr>
                                    <th>Adm. No.<br />Student Name</th>
                                    <th>CIA Marks (Max 30)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($studentList as $key => $student) : ?>
                                    <tr>
                                        <td><?php echo $student['username']; ?><br /><?php echo $student['name']; ?><input type="hidden" name="student_id[]" value="<?php echo $student['id']; ?>"></td>
                                        <td><input type="text" name="cia_marks[]" class="form-control" maxlength="5" value="<?php echo isset($tempMarks[$student['id']]) ? $tempMarks[$student['id']]['day_to_day_marks'] : ''; ?>" <?= \FeatureManager::isFacultyReadOnly('MOD_CIA_MARKS') ? 'readonly' : ''; ?> /></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <input type="hidden" name="secretcode" value="<?php echo $_SESSION['secretcode']; ?>">
                        <div class="d-flex justify-content-between">
                            <button type="submit" name="submit_action" value="submit" class="pull-left btn btn-primary" <?= \FeatureManager::isFacultyReadOnly('MOD_CIA_MARKS') ? 'disabled' : ''; ?>>Validate & Submit Marks</button>
                            <button type="submit" name="submit_action" value="save" class="text-end btn btn-secondary" <?= \FeatureManager::isFacultyReadOnly('MOD_CIA_MARKS') ? 'disabled' : ''; ?>>Save without Submitting</button>
                        </div>
                    </form>
                </div>
                <div class="card-footer">
                    <p class="text-muted">
                        <strong>Note:</strong><br>
                        The <strong>"Submit"</strong> button will finalize and lock your marks submission.<br>
                        The <strong>"Save without Submitting"</strong> button will save your progress temporarily and you can continue later.
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once("facfooter.php"); ?>
```

---

### C. `jntuacea/facviewsecmarks.php` (Standard View Layout)
```php
<?php
require_once __DIR__ . '/bootstrap.php';

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require_once __DIR__ . '/services/FeatureManager.php';
\FeatureManager::requireAccess('MOD_CIA_MARKS');

$page_title = "View";
require_once("facheader.php");
require_once("faculty.class.php");

$facultyObj = new Faculty();

if (!empty($_GET['sub_id']) && !empty($_GET['assessment_number'])) {
    $sub_id = (int)$_GET['sub_id'];
    $assessmentNumber = (int)$_GET['assessment_number'];
    $subjectDetails = $facultyObj->getSubjectDetails($sub_id);
    $studentList1 = $facultyObj->getMappedStudents($sub_id);

    $studentList = [];
    foreach ($studentList1 as $student) {
        $marks = $facultyObj->getStUGLabInternalAssessmentMarks($student['id'], $sub_id, $assessmentNumber);
        $student['marks'] = !empty($marks) ? $marks[0] : null;
        $studentList[] = $student;
    }
} else {
    header("Location: facciamarks.php");
    exit();
}
?>

<div class="container">
    <br />
    <div class="row">
        <div class="col-sm-12">
            <div class="card">
                <div class="card-header">
                    Viewing Continuous Internal Assessment (Skill Oriented Course) Marks - <?php echo $assessmentNumber; ?>
                </div>
                <div class="card-header">
                    <strong>Subject :</strong> <?php echo $subjectDetails['data']['sub_fullname']; ?> (<?php echo $subjectDetails['data']['subcode']; ?>)
                </div>
                <div class="card-body">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>Adm. No<br />Student Name</th>
                                <th style="text-align: center;">CIA Marks (Max 30)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($studentList as $student) :
                                $mark = $student['marks'] ? rtrim(rtrim(number_format($student['marks']['day_to_day_marks'], 1), '0'), '.') : '-';
                            ?>
                                <tr>
                                    <td><?php echo $student['username']; ?><br /><?php echo $student['name']; ?></td>
                                    <td style="text-align: center;"><?php echo $mark; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once("facfooter.php"); ?>
```
