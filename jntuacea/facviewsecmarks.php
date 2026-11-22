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
                                $mark = ($student['marks'] && $student['marks']['day_to_day_marks'] !== null) ? rtrim(rtrim(number_format((float)$student['marks']['day_to_day_marks'] + (float)($student['marks']['internal_test_marks'] ?? 0), 1), '0'), '.') : '-';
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
