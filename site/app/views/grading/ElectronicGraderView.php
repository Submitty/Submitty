<?php

namespace app\views\grading;

use app\controllers\student\LateDaysTableController;
use app\libraries\DateUtils;
use app\libraries\FileUtils;
use app\libraries\Utils;
use app\models\gradeable\Gradeable;
use app\models\gradeable\AutoGradedVersion;
use app\models\gradeable\GradedGradeable;
use app\models\gradeable\LateDayInfo;
use app\models\gradeable\GradeInquiry;
use app\models\gradeable\Submitter;
use app\models\SimpleStat;
use app\models\Team;
use app\models\User;
use app\entities\forum\Thread;
use app\views\AbstractView;
use app\libraries\NumberUtils;
use app\libraries\CodeMirrorUtils;

class ElectronicGraderView extends AbstractView {
    private $user_id_to_User_cache = [];

    /**
     * @param Gradeable $gradeable
     * @param array[] $sections
     * @param SimpleStat[] $component_averages
     * @param SimpleStat[] $testcase_averages
     * @param SimpleStat|null $manual_average
     * @param SimpleStat|null $autograded_average
     * @param SimpleStat|null $overall_average
     * @param int $total_submissions
     * @param int $registered_but_not_rotating
     * @param int $rotating_but_not_registered
     * @param int $viewed_grade
     * @param string $section_type
     * @param int $grade_inquiries
     * @param array<string, int> $graders_of_inquiries
     * @param bool $show_warnings
     * @param int $submissions_in_queue
     * @param int $override_count_with_submission
     * @param int $override_count_without_submission
     * @param array<array{grader_id: string, grader_name: string, time_seconds: int}> $ta_grading_times_by_grader
     * @return string
     */
    public function statusPage(
        Gradeable $gradeable,
        array $sections,
        array $component_averages,
        array $testcase_averages,
        $manual_average,
        $autograded_average,
        $overall_scores,
        $overall_average,
        $histogram_data,
        int $total_submissions,
        int $individual_viewed_grade,
        int $total_students_submitted,
        int $registered_but_not_rotating,
        int $rotating_but_not_registered,
        int $viewed_grade,
        string $section_type,
        int $grade_inquiries,
        array $graders_of_inquiries,
        bool $show_warnings,
        int $submissions_in_queue,
        int $override_count_with_submission,
        int $override_count_without_submission,
        array $ta_grading_times_by_grader = []
    ) {

        $peer = $gradeable->hasPeerComponent();

        $graded = 0;
        $non_late_graded = 0;
        $verified = 0;
        $total = 0;
        $non_late_total = 0;
        $no_team_total = 0;
        $team_total = 0;
        $team_percentage = 0;
        $total_students = 0;
        $graded_total = 0;
        $non_late_graded_total = 0;
        $submitted_total = 0;
        $non_late_submitted_total = 0;
        $submitted_percentage = 0;
        $non_late_submitted_percentage = 0;
        $submitted_percentage_peer = 0;
        $peer_total = 0;
        $peer_graded = 0;
        $peer_percentage = 0;
        $entire_peer_graded = 0;
        $entire_peer_total = 0;
        $total_grading_percentage = 0;
        $non_late_total_grading_percentage = 0;
        $entire_peer_percentage = 0;
        $viewed_total = 0;
        $viewed_percent = 0;
        $overall_total = 0;
        $overall_percentage = 0;
        $autograded_percentage = 0;
        $component_percentages = [];
        $component_overall_score = 0;
        $component_overall_max = 0;
        $component_overall_percentage = 0;

        $warnings = [];

        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('plotly', 'plotly.js'));

        foreach ($sections as $key => $section) {
            // If we allow NULL sections, use any.
            // If not, make sure $key is not NULL
            if ($key === "NULL" && (!array_key_exists('include_null_section', $_COOKIE) || $_COOKIE['include_null_section'] === 'omit')) {
                continue;
            }
            $graded += $section['graded_components'];
            $verified += $section['verified_components'];
            $total += $section['total_components'];
            $non_late_graded += $section['non_late_graded_components'];
            $non_late_total += $section['non_late_total_components'];
            if ($gradeable->isTeamAssignment()) {
                $no_team_total += $section['no_team'];
                $team_total += $section['team'];
            }
        }

        if ($total === 0 && $no_team_total === 0) {
            $graded_percentage = -1;
        }
        elseif ($total === 0 && $no_team_total > 0) {
            $graded_percentage = 0;
        }
        else {
            $graded_percentage = number_format(($graded / $total) * 100, 1);
        }

        if ($graded_percentage !== -1) {
            if ($gradeable->isTeamAssignment()) {
                $total_students = $team_total + $no_team_total;
            }
            else {
                $total_students = $total_submissions;
            }
            $num_peer_components = 0;
            $num_non_peer_components = count($gradeable->getNonPeerComponents());
            $num_components = $num_peer_components + $num_non_peer_components;
            $submitted_total = $num_components > 0 ? $total : 0;
            $non_late_submitted_total = $num_components > 0 ? $non_late_total : 0;
            $graded_total = $num_components > 0 ? round($graded / $num_components, 2) : 0;
            $non_late_graded_total = $num_components > 0 ? round($non_late_graded / $num_components, 2) : 0;
            if ($submitted_total > 0) {
                $total_grading_percentage =  number_format(($graded_total / $submitted_total ) * 100, 1);
            }
            else {
                $total_grading_percentage = 0;
            }

            if ($non_late_submitted_total > 0) {
                $non_late_total_grading_percentage =  number_format(($non_late_graded_total / $non_late_submitted_total ) * 100, 1);
            }
            else {
                $non_late_total_grading_percentage = 0;
            }
            if ($peer) {
                $num_peer_components = count($gradeable->getPeerComponents());
                $num_non_peer_components = count($gradeable->getNonPeerComponents());
                $num_components = $num_peer_components + $num_non_peer_components;
                $graded_total = $num_non_peer_components > 0 ? round($graded / $num_non_peer_components, 2) : 0;
                $submitted_total = $num_components > 0 ? $total : 0;
            }
            if ($total_submissions !== 0) {
                $submitted_percentage = round((($submitted_total) / $total_submissions) * 100, 1);
                $non_late_submitted_percentage = $non_late_submitted_total > 0 ? round((($non_late_submitted_total) / $total_submissions) * 100, 1) : 0;
            }
            //Add warnings to the warnings array to display them to the instructor.
            if ($section_type === "rotating_section" && $show_warnings) {
                if ($registered_but_not_rotating > 0) {
                    $warnings[] = "There are " . $registered_but_not_rotating . " registered students without a rotating section.";
                }
                if ($rotating_but_not_registered > 0) {
                    $warnings[] = "There are " . $rotating_but_not_registered . " unregistered students with a rotating section.";
                }
            }

            if ($gradeable->isTeamAssignment()) {
                $team_percentage = $total_students !== 0 ? round(($team_total / $total_students) * 100, 1) : 0;
            }
            if ($peer) {
                $peer_count = count($gradeable->getPeerComponents());
                $entire_peer_total = 0;
                $total_students_submitted = 0;
                $total_grading_percentage = 0;
                $entire_peer_graded = 0;
                $entire_peer_percentage = 0;
                if ($peer_count > 0 && array_key_exists("peer_stu_grad", $sections)) {
                    if ($num_peer_components > 0) {
                        $total_students_submitted =  floor(($sections['peer_stu_grad']['total_who_submitted']));
                        $submitted_percentage_peer = round((($total_students_submitted) / $total_submissions) * 100, 1);
                        $total_grading_percentage =  number_format(($graded_total / $total_students_submitted ) * 100, 1);
                        $entire_peer_total =  floor(($sections['peer_stu_grad']['view_peer_components']));
                        $entire_peer_graded =  $sections['peer_stu_grad']['view_peer_graded_components'] / $num_peer_components;
                    }
                    if ($entire_peer_total > 0) {
                        $entire_peer_percentage = number_format(($entire_peer_graded / ($entire_peer_total) ) * 100, 1);
                    }
                    else {
                        $entire_peer_percentage = 0;
                    }
                }
                if ($peer_count > 0 && array_key_exists("stu_grad", $sections)) {
                    if ($num_components > 0) {
                        $peer_total =  floor(($sections['stu_grad']['total_components']) / $num_peer_components);
                        $peer_graded =  round($sections['stu_grad']['graded_components'] / $num_peer_components, 2);
                        $peer_percentage = number_format(($sections['stu_grad']['graded_components'] / ($sections['stu_grad']['total_components'] * $sections['stu_grad']['num_gradeables'])) * 100, 1);
                        // Correct the below code when Teams work well with randomization
                        if ($gradeable->isTeamAssignment()) {
                            $peer_total =  floor(($sections['stu_grad']['total_components']) / $num_peer_components);
                            $peer_percentage = number_format(($sections['stu_grad']['graded_components'] / ($sections['stu_grad']['total_components'] * $sections['stu_grad']['num_gradeables'])) * 100, 1);
                        }
                    }
                    if ($peer_total > 0) {
                        $peer_percentage = number_format(($peer_graded / ($peer_total) ) * 100, 1);
                    }
                    else {
                        $peer_percentage = 0;
                    }
                }
            }
            foreach ($sections as $key => &$section) {
                $non_peer_components_count = count($gradeable->getNonPeerComponents());
                $non_zero_non_peer_components_count = $non_peer_components_count !== 0 ? $non_peer_components_count : 1;
                $section['graded'] = round($section['graded_components'] / $non_zero_non_peer_components_count, 1);
                $section['verified'] = round($section['verified_components'] / $non_zero_non_peer_components_count, 1);
                $section['total'] = $section['total_components'];
                $section['non_late_graded'] = round($section['non_late_graded_components'] / $non_zero_non_peer_components_count, 1);
                $section['non_late_verified'] = round($section['non_late_verified_components'] / $non_zero_non_peer_components_count, 1);
                $section['non_late_total'] = $section['non_late_total_components'];// / $non_zero_non_peer_components_count;

                if ($section['total_components'] === 0) {
                    $section['percentage'] = 0;
                    $section['verified_percentage'] = 0;
                }
                else {
                    $section['percentage'] = number_format(($section['graded'] / $section['total']) * 100, 1);
                    $section['verified_percentage'] = number_format(($section['verified'] / $section['total']) * 100, 1);
                }

                if ($section['non_late_total'] === 0) {
                    $section['non_late_percentage'] = 0;
                    $section['non_late_verified_percentage'] = 0;
                }
                else {
                    $section['non_late_percentage'] = number_format(($section['non_late_graded'] / $section['non_late_total']) * 100, 1);
                    $section['non_late_verified_percentage'] = number_format(($section['non_late_verified'] / $section['non_late_total']) * 100, 1);
                }
            }
                unset($section); // Clean up reference

            if ($gradeable->isTaGradeReleased()) {
                if ($peer) {
                    $viewed_total = $entire_peer_total;
                }
                else {
                    $viewed_total = $total;
                }
                $viewed_percent = number_format(($viewed_grade / max($viewed_total, 1)) * 100, 1);
                $individual_viewed_percent = $total_submissions === 0 ? 0 :
                    number_format(($individual_viewed_grade / $total_submissions) * 100, 1);
            }
            if ($overall_average !== null) {
                $overall_total = (float) $overall_average->getMaxValue() + (float) $gradeable->getAutogradingConfig()->getTotalNonExtraCredit();
                if ($overall_total !== 0.0) {
                    $overall_percentage = round($overall_average->getAverageScore() / $overall_total * 100);
                }
            }
            if ($autograded_average !== null) {
                if ($gradeable->getAutogradingConfig()->getTotalNonExtraCredit() !== 0 && $autograded_average->getCount() !== 0) {
                    $autograded_percentage = round($autograded_average->getAverageScore() / $gradeable->getAutogradingConfig()->getTotalNonExtraCredit() * 100);
                }
            }
            if (count($component_averages) !== 0) {
                foreach ($component_averages as $comp) {
                    $component_overall_score += $comp->getAverageScore();
                    $component_overall_max += $comp->getMaxValue();
                    $percentage = 0;
                    $max_value = (float) $comp->getMaxValue();
                    if ($max_value !== 0.0) {
                        $percentage = round($comp->getAverageScore() / $max_value * 100);
                    }
                    $component_percentages[] = $percentage;
                }
                if ((float) $component_overall_max !== 0.0) {
                    $component_overall_percentage = round($component_overall_score / $component_overall_max * 100);
                }
            }
            //This else encompasses the above calculations for Teams
            //END OF ELSE
        }

        //determines if there are any valid rotating sections
        $no_rotating_sections = false;
        if (count($sections) === 0) {
            $no_rotating_sections = true;
        }
        else {
            if ($gradeable->isTeamAssignment()) {
                $valid_teams_or_students = 0;
                foreach ($sections as $section) {
                    $valid_teams_or_students += $section['no_team'] + $section['team'];
                }
                $no_rotating_sections = $valid_teams_or_students === 0;
            }
        }
        $gradeable_id = $gradeable->getId();
        $details_url = $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'details']);
        $this->core->getOutput()->addInternalCss('admin-gradeable.css');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-cookies.js');
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/ta_status/StatusBase.twig", [
            "gradeable_id" => $gradeable_id,
            "semester" => $this->core->getConfig()->getTerm(),
            "course" => $this->core->getConfig()->getCourse(),
            "gradeable_title" => $gradeable->getTitle(),
            "team_assignment" => $gradeable->isTeamAssignment(),
            "ta_grades_released" => $gradeable->isTaGradeReleased(),
            "rotating_sections_error" => (!$gradeable->isGradeByRegistration()) && $no_rotating_sections
                && $this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR,
            "ta_grading_enabled" => $gradeable->isTaGrading(),
            "autograding_enabled" => $gradeable->hasAutogradingConfig() ? $gradeable->getAutogradingConfig()->anyPoints() : false,
            "autograding_non_extra_credit" => $gradeable->hasAutogradingConfig() ? $gradeable->getAutogradingConfig()->getTotalNonExtraCredit() : 0,
            "peer" => $peer,
            "blind_status" => $gradeable->getPeerBlind(),
            "team_total" => $team_total,
            "team_percentage" => $team_percentage,
            "total_students" => $total_students,
            "total_submissions" => $total_submissions,
            "no_team_total"   => $no_team_total,
            "submitted_total" => $submitted_total,
            "non_late_submitted_total" => $non_late_submitted_total,
            "submitted_percentage" => $submitted_percentage,
            "non_late_submitted_percentage" => $non_late_submitted_percentage,
            "submitted_percentage_peer" => $submitted_percentage_peer,
            "graded_total" => $graded_total,
            "non_late_graded_total" => $non_late_graded_total,
            "graded_percentage" => $graded_percentage,
            "peer_total" => $peer_total,
            "peer_graded" => $peer_graded,
            "peer_percentage" => $peer_percentage,
            "entire_peer_total" => $entire_peer_total,
            "total_grading_percentage" => $total_grading_percentage,
            "non_late_total_grading_percentage" => $non_late_total_grading_percentage, //****
            "entire_peer_graded" => $entire_peer_graded,
            "entire_peer_percentage" => $entire_peer_percentage,
            "sections" => $sections,
            "viewed_grade" => $viewed_grade,
            "viewed_total" => $viewed_total,
            "viewed_percent" => $viewed_percent,
            "overall_average" => $overall_average,
            "overall_scores" => $overall_scores,
            "overall_total" => $overall_total,
            "overall_percentage" => $overall_percentage,
            "autograded_percentage" => $autograded_percentage,
            "autograded_average" => $autograded_average,
            "manual_average" => $manual_average,
            "component_averages" => $component_averages,
            "testcase_averages" => $testcase_averages,
            "component_percentages" => $component_percentages,
            "component_overall_score" => $component_overall_score,
            "component_overall_max" => $component_overall_max,
            "component_overall_percentage" => $component_overall_percentage,
            "individual_viewed_grade" => $individual_viewed_grade,
            "total_students_submitted" => $total_students_submitted,
            "individual_viewed_percent" => $individual_viewed_percent ?? 0,
            "grade_inquiries" => $grade_inquiries,
            "graders_of_inquiries" => $graders_of_inquiries,
            "download_zip_url" => $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'download_zip']),
            "bulk_stats_url" => $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'bulk_stats']),
            "details_url" => $details_url,
            "grade_url" => $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'grade']),
            "grade_inquiry_allowed" => $gradeable->isGradeInquiryAllowed(),
            "grade_inquiry_per_component_allowed" => $gradeable->isGradeInquiryPerComponentAllowed(),
            "override_count_with_submission" => $override_count_with_submission,
            "override_count_without_submission" => $override_count_without_submission,
            "histograms" => $histogram_data,
            "ta_grading_times_by_grader" => array_map(function (array $grader_time): array {
                $grader_time["time_display"] = $this->formatTaGradingTime($grader_time["time_seconds"]);
                return $grader_time;
            }, $ta_grading_times_by_grader),
            "include_grade_override" => $_COOKIE['include_grade_override'] ?? 'omit',
            "include_bad_submissions" => $_COOKIE['include_bad_submissions'] ?? 'omit',
            "include_null_section" => $_COOKIE['include_null_section'] ?? 'omit',
            "include_withdrawn_students" => ($_COOKIE['include_withdrawn_students'] ?? 'omit') === 'include',
            "warnings" => $warnings,
            "submissions_in_queue" => $submissions_in_queue,
            "can_manage_teams" => $this->core->getAccess()->canI('grading.electronic.show_edit_teams', ["gradeable" => $gradeable])
        ]);
    }

    public function statPage($users) {

        $gradeable_id = $_REQUEST['gradeable_id'] ?? '';

        $return = <<<HTML

		<div class="content_upload_content">

HTML;
        $this->core->getOutput()->addBreadcrumb("Bulk Upload Forensics", $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'bulk_stats']));

        $return .= <<<HTML
			<div style="padding-left:20px;padding-bottom: 10px;border-radius:3px;padding-right:20px;">
				<table class="table table-striped table-bordered persist-area" id="content_upload_table">
					<tr>
				        <th style = "cursor:pointer;width:25%" id="user_down">User &darr;</th>
				        <th style = "cursor:pointer;width:25%" id="upload_down">Upload Timestamp</th>
				        <th style = "cursor:pointer;width:25%" id="submission_down">Submission Timestamp</th>
				        <th style = "cursor:pointer;width:25%" id="filepath_down">Filepath</th>
					</tr>
HTML;

        foreach ($users as $user => $details) {
            $given_name = htmlspecialchars($details["given_name"]);
            $family_name = htmlspecialchars($details["family_name"]);
            $upload_timestamp = htmlspecialchars($details["upload_time"]);
            $submit_timestamp = htmlspecialchars($details["submit_time"]);
            $filepath = htmlspecialchars($details["file"]);

            $return .= <<<HTML
			<tbody>
				<tr>
					<td>{$family_name}, {$given_name}</td>
                    <td>{$upload_timestamp}</td>
                    <td>{$submit_timestamp}</td>
                    <td>{$filepath}</td>
				</tr>
			</tbody>
HTML;
        }

        $return .= <<<HTML
				</table>
			</div>
			</div>

			<script>
				$("td").click(function(){
					if($(this).attr('id')=="user_down"){
						sortTable(0);
					}
					if($(this).attr('id')=="upload_down"){
						sortTable(1);
					}
					if($(this).attr('id')=="submission_down"){
						sortTable(2);
					}
					if($(this).attr('id')=="filepath_down"){
						sortTable(3);
					}

				});

				function sortTable(sort_element_index){
					var table = document.getElementById("content_upload_table");
					var switching = true;
					while(switching){
						switching=false;
						var rows = table.getElementsByTagName("TBODY");
						for(var i=1;i<rows.length-1;i++){

							var a = rows[i].getElementsByTagName("TR")[0].getElementsByTagName("TD")[sort_element_index];
							var b = rows[i+1].getElementsByTagName("TR")[0].getElementsByTagName("TD")[sort_element_index];
                            // sorted alphabetically by last name or by earliest time
							if((sort_element_index >= 0 && sort_element_index <= 3) ? a.innerHTML>b.innerHTML : parseInt(a.innerHTML) < parseInt(b.innerHTML)){
								rows[i].parentNode.insertBefore(rows[i+1],rows[i]);
								switching=true;
							}
						}
					}

					var row0 = table.getElementsByTagName("TBODY")[0].getElementsByTagName("TR")[0];
					var headers = row0.getElementsByTagName("TD");

					for(var i = 0;i<headers.length;i++){
						var index = headers[i].innerHTML.indexOf(' ↓');

						if(index> -1){

							headers[i].innerHTML = headers[i].innerHTML.substr(0, index);
							break;
						}
					}

					headers[sort_element_index].innerHTML = headers[sort_element_index].innerHTML + ' ↓';

				}

			</script>
HTML;
        return $return;
    }



    /**
     * @param Gradeable $gradeable
     * @param GradedGradeable[] $graded_gradeables
     * @param User[] $teamless_users
     * @param array $graders
     * @param Team[] $empty_teams
     * @param bool $show_all_sections_button
     * @param bool $show_import_teams_button
     * @param bool $show_export_teams_button
     * @param bool $show_edit_teams
     * @param string $past_grade_start_date
     * @param bool $view_all
     * @param string $sort
     * @param string $direction
     * @param bool $anon_mode
     * @param array<int, string> $overrides
     * @param array<string, array{marks: int|float|string, comment: string}> $override_data
     * @param array<string, string> $anon_ids
     * @param bool $inquiry_status
     * @param array<string,bool> $grading_details_columns
     * @param array<string,array<number,array{
     *      gc_id: number,
     *      gc_title: string,
     *      grader_id: string,
     *      ag_user_id: ?string,
     *      ag_team_id: ?string,
     * }>> $active_graders
     * @param bool $is_group_by_clusters
     * @param array<string, string> $algorithms
     * @param ?string $current_algorithm
     * @param array<string, string> $cluster_map
     * @param array<string, int> $ta_grading_times
     * @param array<array{submitter_id: string, grader_id: string, grader_name: string, time_seconds: int}> $ta_grading_times_by_grader
     * @return string
     */
    public function detailsPage(Gradeable $gradeable, array $graded_gradeables, array $teamless_users, array $graders, array $empty_teams, bool $show_all_sections_button, bool $show_import_teams_button, bool $show_export_teams_button, bool $show_edit_teams, string $past_grade_start_date, bool $view_all, string $sort, string $direction, bool $anon_mode, array $overrides, array $override_data, array $anon_ids, bool $inquiry_status, array $grading_details_columns, array $active_graders, bool $is_group_by_clusters = false, array $algorithms = [], ?string $current_algorithm = null, array $cluster_map = [], array $ta_grading_times = [], array $ta_grading_times_by_grader = [], bool $ta_grading_time_schema_available = true) {
        $collapsed_sections = isset($_COOKIE['collapsed_sections']) ? json_decode(rawurldecode($_COOKIE['collapsed_sections'])) : [];

        if (!$this->core->getConfig()->isSubmissionClusteringEnabled()) {
            $is_group_by_clusters = false;
        }

        $peer = false;
        if ($gradeable->hasPeerComponent() && $this->core->getUser()->getGroup() === User::GROUP_STUDENT) {
            $peer = true;
        }
        //Each table column is represented as an array with the following entries:
        // title => displayed title in the table header
        // header_key => unique key of the table header
        $columns = [];
        $columns[] = ["title" => "#", "header_key" => "index"];
        $columns[] = ["title" => "Section", "header_key" => "section"];
        if ($is_group_by_clusters) {
            $columns[] = ["title" => "Cluster", "header_key" => "cluster"];
        }

        $team_and_anon = ($this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER &&
            $gradeable->getLimitedAccessBlind() === 2);

        if ($peer || $anon_mode || $team_and_anon) {
            if ($gradeable->isTeamAssignment()) {
                if ($gradeable->getPeerBlind() === Gradeable::DOUBLE_BLIND_GRADING || $anon_mode || $team_and_anon) {
                    $columns[] = ["title" => "Team ID", "header_key" => "team_id_anon"];
                }
                $peer_and_anon = ($this->core->getUser()->getGroup() === User::GROUP_STUDENT &&
                    $gradeable->getPeerBlind() === Gradeable::DOUBLE_BLIND_GRADING);
                if ($team_and_anon || $peer_and_anon || $anon_mode) {
                    $columns[] = ["title" => "Team Members", "header_key" => "team_members_anon"];
                }
                else {
                    $columns[] = ["title" => "Team ID", "header_key" => "team_id", "data_type" => "number"];
                    $columns[] = ["title" => "Team Name", "header_key" => "team_name"];
                    $columns[] = ["title" => "Team Members", "header_key" => "team_members"];
                }
            }
            elseif ($gradeable->getPeerBlind() !== Gradeable::DOUBLE_BLIND_GRADING && !$anon_mode) {
                $columns[] = ["title" => "Student", "header_key" => "user_id"];
            }
            else {
                $columns[] = ["title" => "Student", "header_key" => "user_id_anon"];
            }
            // NOTE/REDESIGN FIXME: We might have autograding that is
            // penalty only.  The available positive autograding
            // points might be zero.  Testing for autograding > 1 is
            // ignoring the submission limit test case... but this is
            // also imperfect.  We want to render the column if any
            // student has received the penalty.  But if no one has
            // received the penalty maybe we omit it?  (expensive?/confusing?)
            // See also note in ElectronicGradeController.php
            if (count($gradeable->getAutogradingConfig()->getAllTestCases()) > 1 && $peer === false) {
                //if ($gradeable->getAutogradingConfig()->getTotalNonHiddenNonExtraCredit() !== 0) {
                $columns[] = ["title" => "Autograding", "header_key" => "autograding_peer", "data_type" => "string"];
            }
            if ($gradeable->isTaGrading()) {
                $columns[] = ["title" => "Graded Questions", "header_key" => "graded_questions"];
            }
            if ($gradeable->isTeamAssignment() || $gradeable->getPeerBlind() !== Gradeable::DOUBLE_BLIND_GRADING) {
                $columns[] = ["title" => "Grading", "header_key" => "grading"];
            }
            else {
                $columns[] = ["title" => "Grading", "header_key" => "grading_blind"];
            }
            if ($peer === false) {
                $columns[] = ["title" => "Total", "header_key" => "total"];
            }
            $columns[] = ["title" => "Active Version", "header_key" => "active_version"];
        }
        else {
            if ($gradeable->isTeamAssignment()) {
                if ($show_edit_teams) {
                    $columns[] = ["title" => "Edit Teams", "header_key" => "team_edit"];
                    $columns[] = ["title" => "Team ID", "header_key" => "team_id", "data_type" => "number"];
                    $columns[] = ["title" => "Team Name", "header_key" => "team_name"];
                    $columns[] = ["title" => "Team Members", "header_key" => "team_members"];
                }
                else {
                    $columns[] = ["title" => "Team ID", "header_key" => "team_id", "data_type" => "number"];
                    $columns[] = ["title" => "Team Name", "header_key" => "team_name"];
                    $columns[] = ["title" => "Team Members", "header_key" => "team_members"];
                }
            }
            else {
                if ($this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER && $gradeable->getLimitedAccessBlind() === Gradeable::SINGLE_BLIND_GRADING) {
                    $columns[] = ["title" => "Student", "header_key" => "user_id_anon"];
                }
                else {
                    $columns[] = ["title" => "User ID", "header_key" => "user_id", "data_type" => "string"];
                    $columns[] = ["title" => "First Name", "header_key" => "user_given", "data_type" => "string"];
                    $columns[] = ["title" => "Last Name", "header_key" => "user_family", "data_type" => "string"];
                }
            }
            // NOTE/REDESIGN FIXME: Same note as above.
            if (count($gradeable->getAutogradingConfig()->getAllTestCases()) > 1) {
                //if ($gradeable->getAutogradingConfig()->getTotalNonExtraCredit() !== 0) {
                $columns[] = ["title" => "Autograding", "header_key" => "autograding", "data_type" => "string"];
            }
            if ($gradeable->isTaGrading()) {
                $columns[] = ["title" => "Graded Questions", "header_key" => "graded_questions"];
            }
            if ($this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER && $gradeable->getLimitedAccessBlind() === Gradeable::SINGLE_BLIND_GRADING) {
                $columns[] = ["title" => "Grading", "header_key" => "grading_blind"];
            }
            else {
                $columns[] = ["title" => "Grading", "header_key" => "grading"];
            }
            $columns[] = ["title" => "Total", "header_key" => "total"];
            $columns[] = ["title" => "Active Version", "header_key" => "active_version"];
            if ($gradeable->isTaGradeReleased()) {
                $columns[] = ["title" => "Viewed Grade", "header_key" => "viewed_grade"];
            }
        }
        if ($gradeable->isTaGrading() && !$peer && $ta_grading_time_schema_available) {
            $columns[] = ["title" => "TA Time (m:ss)", "header_key" => "ta_time"];
        }

        //Convert rows into sections and prepare extra row info for things that
        // are too messy to calculate in the template.
        $ta_time_tooltips = [];
        foreach ($ta_grading_times_by_grader as $grader_time) {
            $submitter_id = $grader_time['submitter_id'];
            $ta_time_tooltips[$submitter_id][] = $grader_time['grader_name'] . ' (' . $grader_time['grader_id'] . '): '
                . $this->formatTaGradingTime($grader_time['time_seconds']);
        }
        $sections = [];
        foreach ($graded_gradeables as $row) {
            //Extra info for the template

            $late_day_info = $this->core->getQueries()->getLateDayInfoForSubmitterGradeable($row->getSubmitter(), $row);
            $on_time_submission = true;
            if ($late_day_info !== null) {
                if (!$gradeable->isTeamAssignment()) {
                    $on_time_submission = $late_day_info->isOnTimeSubmission();
                }
                else { //A Team gradeable submission is bad only when all team members have a bad submission
                    foreach ($late_day_info as $member_submission) {
                        if (!$member_submission->isOnTimeSubmission()) {
                            $on_time_submission = false;
                            break;
                        }
                    }
                }
            }

            $submitter_id = $row->getSubmitter()->getId();
            $info = [
                "graded_gradeable" => $row,
                "on_time_submission" => $on_time_submission,
                "ta_time" => $this->formatTaGradingTime($ta_grading_times[$submitter_id] ?? 0),
                "ta_time_tooltip" => implode("\n", $ta_time_tooltips[$submitter_id] ?? [])
            ];
            if ($peer) {
                $section_title = "PEER STUDENT GRADER";
            }
            elseif ($is_group_by_clusters) {
                $submitter_id = $row->getSubmitter()->getId();
                $section_title = $cluster_map[$submitter_id] ?? "Unclustered";
            }
            elseif ($gradeable->isGradeByRegistration()) {
                $section_title = $row->getSubmitter()->getRegistrationSection();
            }
            else {
                $section_title = $row->getSubmitter()->getRotatingSection();
            }
            if ($section_title === null) {
                $section_title = "NULL";
            }

            if (isset($graders[$section_title]) && count($graders[$section_title]) > 0) {
                $section_grader_ids = [];
                foreach ($graders[$section_title] as $user) {
                    if ($user->getGroup() <= $gradeable->getMinGradingGroup()) {
                        $section_grader_ids[] = $user->getId();
                    }
                }
                if (count($section_grader_ids) > 0) {
                    $section_graders = implode(", ", $section_grader_ids);
                }
                else {
                    $section_graders = "Nobody";
                }
            }
            else {
                $section_graders = "Nobody";
            }

            if ($peer) {
                $section_graders = $this->core->getUser()->getId();
            }

            //Team edit button, specifically the onclick event.
            if ($gradeable->isTeamAssignment()) {
                $reg_section = ($row->getSubmitter()->getRegistrationSection() === null) ? "NULL" : $row->getSubmitter()->getRegistrationSection();
                $rot_section = ($row->getSubmitter()->getRotatingSection() === null) ? "NULL" : $row->getSubmitter()->getRotatingSection();
                $user_assignment_setting_json = json_encode($row->getSubmitter()->getTeam()->getAssignmentSettings($gradeable));
                $members = json_encode($row->getSubmitter()->getTeam()->getMembers());
                $pending_members = $row->getSubmitter()->getTeam()->getInvitations();
                $pending_members_json = json_encode($pending_members);
                $multiple_invites = [];
                foreach ($pending_members as $pending_member_id) {
                    $pending_member = $this->core->getQueries()->getUserById($pending_member_id);
                    $multiple_invites[] = $pending_member->hasMultipleTeamInvites($gradeable->getId());
                }
                $multiple_invites_json = json_encode($multiple_invites);
                $lock_date = DateUtils::dateTimeToString($gradeable->getTeamLockDate(), false);
                $team_name = addslashes($row->getSubmitter()->getTeam()->getTeamName() ?? "");
                $info["team_edit_onclick"] = "adminTeamForm(false, '{$row->getSubmitter()->getId()}', '{$reg_section}', '{$rot_section}', {$user_assignment_setting_json}, {$members}, {$pending_members_json}, {$multiple_invites_json}, {$gradeable->getTeamSizeMax()},'{$lock_date}', '{$team_name}');";
                $team_history = ($row->getSubmitter()->getTeam()->getAssignmentSettings($gradeable))["team_history"] ?? null;
                $last_edit_date = ($team_history === null || count($team_history) === 0) ? null : $team_history[count($team_history) - 1]["time"];
                $edited_past_lock_date = ($last_edit_date === null) ? false : (DateUtils::calculateDayDiff($last_edit_date, $gradeable->getTeamLockDate()) < 0);
                $info["edited_past_lock_date"] = $edited_past_lock_date;
            }

            //List of graded components
            $info["graded_groups"] = [];
            foreach ($gradeable->getComponents() as $component) {
                $ta_graded_gradeable = $row->getOrCreateTaGradedGradeable();
                $graded_component = $ta_graded_gradeable->getGradedComponent($component, $this->core->getUser());
                $grade_inquiry = $graded_component !== null ? $row->getGradeInquiryByGcId($graded_component->getComponentId()) : null;

                if ($component->isPeerComponent()) {
                    $container = $ta_graded_gradeable->getGradedComponentContainer($component);
                    $current_user_graded = $graded_component !== null;
                    $someone_else_graded = false;

                    if ($container !== null) {
                        foreach ($container->getGradedComponents() as $other_graded_component) {
                            if ($other_graded_component->getGrader()->getId() !== $this->core->getUser()->getId()) {
                                $someone_else_graded = true;
                                break;
                            }
                        }
                    }

                    if ($current_user_graded && $someone_else_graded) {
                        $info["graded_groups"][] = 4;
                    }
                    elseif ($current_user_graded) {
                        $info["graded_groups"][] = "peer-right-half";
                    }
                    elseif ($someone_else_graded) {
                        $info["graded_groups"][] = "peer-left-half";
                    }
                    elseif ($ta_graded_gradeable->isComplete($this->core->getUser())) {
                        $info["graded_groups"][] = "peer-null";
                    }
                    else {
                        $info["graded_groups"][] = "peer-no-submission";
                    }
                }
                elseif ($graded_component === null) {
                    //non-peer not graded
                    $info["graded_groups"][] = "NULL";
                }
                elseif ($grade_inquiry !== null && $grade_inquiry->getStatus() === GradeInquiry::STATUS_ACTIVE && $gradeable->isGradeInquiryPerComponentAllowed()) {
                    $info["graded_groups"][] = "grade-inquiry";
                }
                elseif (!$graded_component->getVerifier()) {
                    //no verifier exists, show the grader group
                    $info["graded_groups"][] = $graded_component->getGrader()->getGroup();
                }
                elseif ($graded_component->getGrader()->accessFullGrading()) {
                    //verifier exists and original grader is full access, show verifier grader group
                    $info["graded_groups"][] = $graded_component->getVerifier()->getGroup();
                }
                else {
                    //verifier exists and limited access grader, change the group to show semicircle on the details page
                    $info["graded_groups"][] = "verified";
                }
            }

            //More complicated info generation should go here


            //-----------------------------------------------------------------
            // Now insert this student into the list of sections

            $found = false;
            for ($i = 0; $i < count($sections); $i++) {
                if ($sections[$i]["title"] === $section_title) {
                    $found = true;
                    $sections[$i]["rows"][] = $info;
                    break;
                }
            }
            //Not found? Create it
            if (!$found) {
                $sections[] = ["title" => $section_title, "rows" => [$info], "graders" => $section_graders];
            }
        }

        // TODO: this duplication is not ideal
        foreach ($teamless_users as $teamless_user) {
            //Extra info for the template
            $info = [
                "user" => $teamless_user
            ];

            if ($peer) {
                $section_title = "PEER STUDENT GRADER";
            }
            elseif ($is_group_by_clusters) {
                $section_title = $cluster_map[$teamless_user->getId()] ?? "Unclustered";
            }
            elseif ($gradeable->isGradeByRegistration()) {
                $section_title = $teamless_user->getRegistrationSection();
            }
            else {
                $section_title = $teamless_user->getRotatingSection();
            }
            if ($section_title === null) {
                $section_title = "NULL";
            }

            if (isset($graders[$section_title]) && count($graders[$section_title]) > 0) {
                $section_graders = implode(", ", array_map(function (User $user) {
                    return $user->getId();
                }, $graders[$section_title]));
            }
            else {
                $section_graders = "Nobody";
            }
            if ($peer) {
                $section_graders = $this->core->getUser()->getId();
            }

            //Team edit button, specifically the onclick event.
            $reg_section = $teamless_user->getRegistrationSection() ?? 'NULL';
            $rot_section = $teamless_user->getRotatingSection() ?? 'NULL';
            $lock_date = DateUtils::dateTimeToString($gradeable->getTeamLockDate(), false);
            $info['new_team_onclick'] = "adminTeamForm(true, '{$teamless_user->getId()}', '{$reg_section}', '{$rot_section}', [], [], [], [], {$gradeable->getTeamSizeMax()},'{$lock_date}');";

            //-----------------------------------------------------------------
            // Now insert this student into the list of sections

            $found = false;
            for ($i = 0; $i < count($sections); $i++) {
                if ($sections[$i]["title"] === $section_title) {
                    $found = true;
                    $sections[$i]["teamless_users"][] = $info;
                    break;
                }
            }
            //Not found? Create it
            if (!$found) {
                $sections[] = ["title" => $section_title, "teamless_users" => [$info], "graders" => $section_graders];
            }
        }

        //sorts sections numerically, NULL always at the end
        usort($sections, function ($a, $b) {
            if ($a['title'] === 'NULL' || $b['title'] === 'NULL') {
                return $a['title'] === 'NULL' ? 1 : -1;
            }
            return strnatcmp($a['title'], $b['title']); // use strnatcmp to sort 9 before 10
        });

        $empty_team_info = [];
        foreach ($empty_teams as $team) {
            $user_assignment_setting_json = isset($row) ? json_encode($row->getSubmitter()->getTeam()->getAssignmentSettings($gradeable)) : '{}';
            $reg_section = ($team->getRegistrationSection() === null) ? "NULL" : $team->getRegistrationSection();
            $rot_section = ($team->getRotatingSection() === null) ? "NULL" : $team->getRotatingSection();
            $lock_date = DateUtils::dateTimeToString($gradeable->getTeamLockDate(), false);
            $team_name = isset($row) ? $row->getSubmitter()->getTeam()->getTeamName() : '';

            $empty_team_info[] = [
                "team_edit_onclick" => "adminTeamForm(false, '{$team->getId()}', '{$reg_section}', '{$rot_section}', {$user_assignment_setting_json}, [], [], [], {$gradeable->getTeamSizeMax()},'{$lock_date}', '{$team_name}');"
            ];
        }

        $grader_registration_sections = $gradeable->getGraderAssignmentMethod() === Gradeable::ROTATING_SECTION ? $gradeable->getRotatingGraderSections()[$this->core->getUser()->getId()] ?? [] : $this->core->getUser()->getGradingRegistrationSections();
        // Peer Student Grader has no registration sections but they are still assigned to some students in peer grading gradeables.
        if ($peer) {
            // $graded_gradeables contains information about the submitter assigned to the peer grader
            $grader_registration_sections = $graded_gradeables;
        }

        $message = "";
        $message_warning = false;
        if ($this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR || $this->core->getUser()->getGroup() === User::GROUP_FULL_ACCESS_GRADER) {
            if ($view_all) {
                if (count($grader_registration_sections) !== 0) {
                    $message = 'Notice: You are assigned to grade a subset of students for this gradeable, but you are currently viewing all students. Toggle "Only Assigned Sections" to see only your sections.';
                    $message_warning = true;
                }
            }
            elseif (count($grader_registration_sections) === 0) {
                $message = 'Notice: You are not assigned to grade any students for this gradeable. Untoggle "Only Assigned Sections" to see the whole class.';
                $message_warning = true;
            }
        }
        elseif (count($grader_registration_sections) === 0) {
            $message = 'Notice: You are not assigned to grade any students for this gradeable.';
        }
        if ($inquiry_status) {
            $notice = "Notice: You are viewing students with active grade inquiries.";
            $message .= ($message === "") ? $notice : "\n" . $notice;
            $message_warning = true;
        }

        $team_gradeable_view_history = $gradeable->isTeamAssignment() ? $this->core->getQueries()->getAllTeamViewedTimesForGradeable($gradeable) : [];
        foreach ($team_gradeable_view_history as $team_id => $team) {
            $not_viewed_yet = true;
            $hover_over_string = "";
            ksort($team_gradeable_view_history[$team_id]);
            ksort($team);
            foreach ($team as $user => $value) {
                if ($value !== null) {
                    $not_viewed_yet = false;
                    $date_object = new \DateTime($value);
                    $hover_over_string .= "Viewed by " . $user . " at " . $date_object->format('F d, Y g:i') . "\n";
                }
                else {
                    $hover_over_string .= "Not viewed by " . $user . "\n";
                }
            }

            if ($not_viewed_yet) {
                $team_gradeable_view_history[$team_id]['hover_string'] = '';
            }
            else {
                $team_gradeable_view_history[$team_id]['hover_string'] = $hover_over_string;
            }
        }

        $shown_columns = array_filter($columns, function ($column) use ($grading_details_columns) {
            return !array_key_exists($column['header_key'], $grading_details_columns) || $grading_details_columns[$column['header_key']];
        });

        $details_base_url = $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'details']);
        $details_base_path = '\/gradeable\/' . $gradeable->getId() . '/grading/details';
        $this->core->getOutput()->addInternalCss('details.css');
        $this->core->getOutput()->addInternalCss('admin-gradeable.css');
        $this->core->getOutput()->addInternalJs('details.js');
        $this->core->getOutput()->addInternalJs('collapsible-panels.js');
        $this->core->getOutput()->addInternalCss('admin-team-form.css');
        $this->core->getOutput()->addInternalJs('admin-team-form.js');
        $this->core->getOutput()->addInternalJs('drag-and-drop.js');
        $this->core->getOutput()->addVendorJs('bootstrap/js/bootstrap.bundle.min.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-cookies.js');
        $this->core->getOutput()->addInternalJs('electronic-grading.js');
        $this->core->getOutput()->enableMobileViewport();
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/Details.twig", [
            "gradeable" => $gradeable,
            "sections" => $sections,
            "graders" => $graders,
            "empty_teams" => $empty_teams,
            "empty_team_info" => $empty_team_info,
            "team_gradeable_view_history" => $team_gradeable_view_history,
            "view_all" => $view_all,
            "anon_mode" => $anon_mode,
            "inquiry_status" => $inquiry_status,
            "toggle_anon_button" => ($this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR || $this->core->getUser()->getGroup() === User::GROUP_FULL_ACCESS_GRADER),
            "show_all_sections_button" => $show_all_sections_button,
            'grade_inquiry_only_button' => ($this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR || $this->core->getUser()->getGroup() === User::GROUP_FULL_ACCESS_GRADER || $this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER),
            "full_access_grader_permission" => ($this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR || $this->core->getUser()->getGroup() === User::GROUP_FULL_ACCESS_GRADER),
            "is_limited_access_grader" => ($this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER),
            "show_import_teams_button" => $show_import_teams_button,
            "show_export_teams_button" => $show_export_teams_button,
            "past_grade_start_date" => $past_grade_start_date,
            "columns" => $shown_columns,
            "all_columns" => $columns,
            "is_group_by_clusters" => $is_group_by_clusters,
            "is_clustering_allowed" => $this->core->getConfig()->isSubmissionClusteringEnabled(),
            "algorithms" => $algorithms,
            "current_algorithm" => $current_algorithm,
            "create_clustering_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'create_clustering']),
            "check_clustering_status_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'clustering', 'status']),
            "export_teams_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'teams', 'export']),
            "randomize_team_rotating_sections_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'teams', 'randomize_rotating']),
            "grade_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'grade']),
            "peer" => $peer,
            "details_base_url" => $details_base_url,
            "details_base_path" => $details_base_path,
            "collapsed_sections" => $collapsed_sections,
            "sort" => $sort,
            "direction" => $direction,
            "can_regrade" => $this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR,
            "is_team" => $gradeable->isTeamAssignment(),
            "is_vcs" => $gradeable->isVcs(),
            "stats_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'status']),
            "semester" => $this->core->getConfig()->getTerm(),
            "course" => $this->core->getConfig()->getCourse(),
            "course_url" => $this->core->buildCourseUrl([]),
            "storage_key" => $this->core->getConfig()->getTerm() . '-' . $this->core->getConfig()->getCourse() . '-' . $gradeable->getId() . '-message',
            "blind_status" => $gradeable->getPeerBlind(),
            "is_instructor" => $this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR,
            "is_student" => $this->core->getUser()->getGroup() === User::GROUP_STUDENT,
            "message" => $message,
            "message_warning" => $message_warning,
            "overrides" => $overrides,
            "override_data" => $override_data,
            "anon_ids" => $anon_ids,
            "max_team_name_length" => Team::MAX_TEAM_NAME_LENGTH,
            "active_graders" => $active_graders,
            "csrf_token" => $this->core->getCsrfToken()
        ]);
    }

    private function formatTaGradingTime(int $seconds): string {
        $seconds = max(0, $seconds);
        return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    public function adminTeamForm(Gradeable $gradeable, $all_reg_sections, $all_rot_sections, $students) {
        $student_full = Utils::getAutoFillData($students);

        return $this->core->getOutput()->renderTwigTemplate("grading/AdminTeamForm.twig", [
            "gradeable_id" => $gradeable->getId(),
            "student_full" => $student_full,
            "view" => isset($_REQUEST["view"]) ? $_REQUEST["view"] : null,
            "all_reg_sections" => $all_reg_sections,
            "all_rot_sections" => $all_rot_sections,
            "csrf_token" => $this->core->getCsrfToken(),
            "team_submit_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'teams', 'new'])
        ]);
    }

    public function importTeamForm(Gradeable $gradeable) {
        return $this->core->getOutput()->renderTwigTemplate("grading/ImportTeamForm.twig", [
            "gradeable_id" => $gradeable->getId(),
            "csrf_token" => $this->core->getCsrfToken(),
            "team_import_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'teams', 'import'])
        ]);
    }


    public function randomizeButtonWarning(Gradeable $gradeable) {
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/RandomizeButtonWarning.twig", [
            "randomize_team_rotating_sections_url" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'teams', 'randomize_rotating'])
        ]);
    }

    //The student not in section variable indicates that an full access grader is viewing a student that is not in their
    //assigned section. canViewWholeGradeable determines whether hidden testcases can be viewed.
    public function hwGradingPage(Gradeable $gradeable, GradedGradeable $graded_gradeable, int $display_version, float $progress, bool $show_hidden_cases, bool $can_inquiry, bool $can_verify, bool $show_verify_all, bool $show_silent_edit, int $late_status, int $rollback_submission, $sort, $direction, $from, array $solution_ta_notes, array $submitter_itempool_map, $anon_mode, $blind_grading, bool $clustering_enabled = false, bool $clusters_exist = false, bool $ta_grading_cluster_mode = false, bool $is_clustered = false, int $cluster_student_count = 0, ?string $cluster_name = null, ?string $ta_grading_time_session_id = null) {
        $grading_time_session_id = $ta_grading_time_session_id;
        $this->core->getOutput()->addInternalCss('admin-gradeable.css');
        $this->core->getOutput()->addInternalCss('ta-grading.css');
        $isPeerPanel = false;
        $isStudentInfoPanel = true;
        $isDiscussionPanel = false;
        $isGradeInquiryPanel = false;
        $isPeerAutograding = $gradeable->getPeerAutograding();
        $isPeerRubric = $gradeable->getPeerRubric();
        $isPeerFiles = $gradeable->getPeerFiles();
        $isPeerSolutions = $gradeable->getPeerSolutions();
        $isPeerDiscussion = $gradeable->getPeerDiscussion();
        $is_peer_grader = false;
        $isPeerParticipationPanel = false;
        // WIP: Replace this logic when there is a definitive way to get my peer-ness
        // If this is a peer gradeable but I am not allowed to view the peer panel, then I must be a peer.
        if ($gradeable->hasPeerComponent()) {
            if ($this->core->getUser()->getGroup() !== 4) {
                $isPeerPanel = true;
                $isStudentInfoPanel = true;
                $isPeerParticipationPanel = true;
            }
            else {
                $isPeerPanel = false;
                $isStudentInfoPanel = false;
                $is_peer_grader = true;
            }
        }
        $isPeerGrader = $is_peer_grader;
        if ($graded_gradeable->getGradeable()->isDiscussionBased()) {
            $isDiscussionPanel = true;
        }
        $isGradeInquiryPanel = true;
        $limimted_access_blind = false;
        if ($gradeable->getLimitedAccessBlind() === 2 && $this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER) {
            $limimted_access_blind = true;
            $isStudentInfoPanel = false;
        }
        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('mermaid', 'mermaid.min.js'));
        $this->core->getOutput()->enableMobileViewport();

        $display_version_instance = $graded_gradeable->getAutoGradedGradeable()->getAutoGradedVersionInstance($display_version);

        $return = "";
        $is_notebook = $gradeable->getAutogradingConfig()->isNotebookGradeable();

        //$ta_grading is used in AutoGradingView to determine if hidden autograding points will be shown, we want to always show them to graders unless they are peer graders
        $ta_grading = $this->core->getUser()->getGroup() !== User::GROUP_STUDENT;

        $this->core->getOutput()->addInternalModuleJs("resizable-panels.js");

        $error_message = [
            "color" => "",
            "message" => ""
        ];
        // if this is a withdrawn student, we should display it first
        if (!$gradeable->isTeamAssignment() && $graded_gradeable->getSubmitter()->getUser()->getRegistrationType() === "withdrawn") {
            $error_message = [
                "color" => "var(--standard-vibrant-yellow)", // canary yellow
                "message" => "Withdrawn Student"
            ];
        }
        if (!$is_peer_grader && $graded_gradeable->hasOverriddenGrades()) {
            $total_possible = $gradeable->getAutogradingConfig()->getTotalNonExtraCredit() + $gradeable->getManualGradingPoints();
            $overridden_message = "Overridden grades: " . $graded_gradeable->getTotalScore() . " / " . $total_possible;
            $overridden_comment = trim($graded_gradeable->getOverriddenComment());
            if ($overridden_comment !== "") {
                $overridden_message .= " (Reason: " . $overridden_comment . ")";
            }
            $error_message = [
                "color" => "var(--standard-vibrant-yellow)", // canary yellow
                "message" => $overridden_message
            ];
        }
        elseif ($graded_gradeable->getAutoGradedGradeable()->getActiveVersion() === LateDayInfo::STATUS_NO_ACTIVE_VERSION) {
            if ($graded_gradeable->getAutoGradedGradeable()->hasSubmission()) {
                $error_message = [
                    "color" => "var(--standard-creamsicle-orange)", // mango orange
                    "message" => "Cancelled Submission"
                ];
            }
            else {
                $error_message = [
                    "color" => "var(--standard-light-pink)", // lipstick pink (purple)
                    "message" => "No Submission"
                ];
            }
        }
        elseif ($late_status !== LateDayInfo::STATUS_GOOD && $late_status !== LateDayInfo::STATUS_LATE && $rollback_submission > 0) {
            $error_message = [
                "color" => "var(--standard-creamsicle-orange)",
                "message" => "Bad Submission (Rollback to valid submission - Version #" . $rollback_submission . ")"
            ];
        }
        elseif ($late_status !== LateDayInfo::STATUS_GOOD && $late_status !== LateDayInfo::STATUS_LATE) {
            if ($gradeable->isTeamAssignment()) {
                $error_message = [
                    "color" => "var(--standard-red-orange)",
                    "message" => "Bad Submission (At least 1 team member has no valid submission)"
                ];
            }
            else {
                $error_message = [
                    "color" => "var(--standard-red-orange)", // fire engine red
                    "message" => "Bad Submission (No valid submission available)"
                ];
            }
        }
        elseif ($late_status === LateDayInfo::STATUS_LATE) {
            $error_message = [
                "color" => "var(--standard-medium-orange)", // fire engine red
                "message" => "Late Submission (Using one or more late days)"
            ];
        }
        elseif ($graded_gradeable->getAutoGradedGradeable()->hasSubmission() && count($display_version_instance->getFiles()["submissions"]) > 1 && $gradeable->isBulkUpload()) {
            $pattern_match_flag = false;
            foreach ($display_version_instance->getFiles()["submissions"] as $key => $value) {
                if (!FileUtils::isSubmissionMetaFile($key) && $key !== 'upload.pdf') {
                    $pattern_match_flag = true;
                }
            }

            // This would be more dynamic if $display_version_instance included an expected number, requires more database changes
            if ($pattern_match_flag === true) {
                $error_message = [
                    "color" => "var(--standard-vibrant-yellow)", // canary yellow
                    "message" => "Multiple files within submissions"
                ];
            }
        }

        $return .= <<<HTML
        		<div class="content" id="electronic-gradeable-container">
        		    <div class="content-items-container">
                    <div class="content-item content-item-right">
HTML;

            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderNavigationBar', $graded_gradeable, $progress, $gradeable->hasPeerComponent(), $sort, $direction, $from, ($this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER && $gradeable->getLimitedAccessBlind() === 2), $anon_mode, $blind_grading, $clustering_enabled, $clusters_exist, $ta_grading_cluster_mode, $is_clustered, $cluster_student_count, $cluster_name);
            $return .= $this->core->getOutput()->renderTemplate(
                ['grading', 'ElectronicGrader'],
                'renderGradingPanelHeader',
                $isPeerPanel,
                $isPeerGrader,
                $isPeerAutograding,
                $isPeerRubric,
                $isPeerFiles,
                $isPeerSolutions,
                $isPeerDiscussion,
                $isStudentInfoPanel,
                $isDiscussionPanel,
                $isGradeInquiryPanel,
                $gradeable->getAutogradingConfig()->isNotebookGradeable(),
                $error_message['color'],
                $error_message['message'],
                $isPeerParticipationPanel
            );

            $return .= <<<HTML
                <div class="panels-container">
                    <div class="two-panel-cont">
                         <div class="two-panel-item two-panel-left active">
                            <div class="panel-item-section left-top"></div>
                            <div class="panel-item-section-drag-bar panel-item-left-drag"></div>
                            <div class="panel-item-section left-bottom"></div>
                         </div>
                         <div class="two-panel-drag-bar active">
                         </div>
                         <div class="two-panel-item two-panel-right">
                            <div class="panel-item-section right-top"></div>
                            <div class="panel-item-section-drag-bar panel-item-right-drag"></div>
                            <div class="panel-item-section right-bottom"></div>
                         </div>
                    </div>
HTML;



        if (!$isPeerGrader || $isPeerAutograding) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderAutogradingPanel', $display_version_instance, $show_hidden_cases, $ta_grading, $graded_gradeable);
        }
        if (!$isPeerGrader || $isPeerFiles) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderSubmissionPanel', $graded_gradeable, $display_version, $limimted_access_blind, $anon_mode);
        }
        //If TA grading isn't enabled, the rubric won't actually show up, but the template should be rendered anyway to prevent errors, as the code references the rubric panel
        if (!$isPeerGrader || $isPeerRubric) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderRubricPanel', $graded_gradeable, $display_version, $can_verify, $show_verify_all, $show_silent_edit, $is_peer_grader, $ta_grading_cluster_mode, $is_clustered, $cluster_student_count, $grading_time_session_id);
        }
        if (!$isPeerGrader || $isPeerSolutions) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderSolutionTaNotesPanel', $gradeable, $solution_ta_notes, $submitter_itempool_map);
        }

        if ($isPeerPanel) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderPeerPanel', $graded_gradeable, $display_version);
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderPeerEditMarksPanel', $graded_gradeable);
        }
        if ($isPeerParticipationPanel) {
            $anonymize = $anon_mode || $blind_grading !== 'unblind';
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderPeerParticipationPanel', $graded_gradeable, $anonymize);
        }
        if ($isDiscussionPanel) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderDiscussionForum', $graded_gradeable->getGradeable()->getDiscussionThreadId(), $graded_gradeable->getSubmitter(), $graded_gradeable->getGradeable()->isTeamAssignment());
        }

        if ($is_notebook) {
            $this->core->getOutput()->addInternalJs('gradeable-notebook.js');
            $this->core->getOutput()->addInternalCss('gradeable-notebook.css');
            $this->core->getOutput()->addInternalCss('submitbox.css');
            /*Prevents notebook from throwing errors since it depends
            * on file upload to be initialized but might not be good
            * to import the entire drag-and-drop js file into grading
            */
            $this->core->getOutput()->addInternalJs('drag-and-drop.js');

            $notebook_model = $gradeable->getAutogradingConfig()->getUserSpecificNotebook(
                $graded_gradeable->getSubmitter()->getId()
            );

            $notebook = $notebook_model->getNotebook();
            $image_data = $notebook_model->getImagePaths();
            $testcase_messages = $display_version_instance !== null ? $display_version_instance->getTestcaseMessages() : [];
            $highest_version = $graded_gradeable->getAutoGradedGradeable()->getHighestVersion();

            $notebook_data = $notebook_model->getMostRecentNotebookSubmissions(
                $display_version,
                $notebook,
                $graded_gradeable->getSubmitter()->getId(),
                $display_version,
                $graded_gradeable->getGradeableId()
            );

            $old_files = [];
            if ($display_version_instance !== null) {
                for ($i = 1; $i <= $notebook_model->getNumParts(); $i++) {
                    foreach ($display_version_instance->getPartFiles($i)['submissions'] as $file) {
                        $old_files[] = [
                            'name' => str_replace('\'', '\\\'', $file['name']),
                            'size' => number_format($file['size'] / 1024, 2),
                            'part' => $i,
                            'path' => $this->setAnonPath($file['path'], $gradeable->getId())
                        ];
                    }
                }
            }

            $return .= $this->core->getOutput()->renderTemplate(
                ['grading', 'ElectronicGrader'],
                'renderNotebookPanel',
                $notebook_data,
                $testcase_messages,
                $image_data,
                $gradeable->getId(),
                $highest_version,
                $old_files,
                $graded_gradeable->getSubmitter()->getId(),
                $gradeable->hasAllowedTime(),
                $gradeable->getUserAllowedTime($graded_gradeable->getSubmitter()->getUser()) ?? -1
            );
        }

        CodeMirrorUtils::loadDefaultDependencies($this->core);
        $this->core->getOutput()->addInternalCss('highlightjs/atom-one-light.css');
        $this->core->getOutput()->addInternalCss('highlightjs/atom-one-dark.css');
        $this->core->getOutput()->addInternalCss('table.css');
        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('highlight.js', 'highlight.min.js'));
        $this->core->getOutput()->addInternalJs('markdown-code-highlight.js');

        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('twigjs', 'twig.min.js'));
        $this->core->getOutput()->addModuleJs($this->core->getOutput()->timestampResource(FileUtils::joinPaths('pdf', 'pdfjs-shim.js'), 'js'));

        // Add MarkerJS libraries globally for image annotation
        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('markerjs3', 'markerjs3.js'));
        $this->core->getOutput()->addVendorJs(FileUtils::joinPaths('markerjs3', 'markerjs-ui.umd.js'));
        // this css doesn't load properly if added to ImageAnnotationEmbedded.twig so we add it here instead
        $this->core->getOutput()->addInternalCss(FileUtils::joinPaths('image', 'image_annotation.css'));

        $this->core->getOutput()->addInternalJs('gradeable.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-rubric.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-keymap.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-keymap-init.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-init.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-panels.js');
        $this->core->getOutput()->addInternalModuleJs('ta-grading-panels-init.js');
        $this->core->getOutput()->addInternalModuleJs('ImageAnnotationEmbedded.js');

        if ($this->core->getUser()->getGroup() < User::GROUP_LIMITED_ACCESS_GRADER || ($gradeable->getLimitedAccessBlind() !== 2 && $this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER)) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderInformationPanel', $graded_gradeable, $display_version_instance);
        }
        if ($this->core->getUser()->getGroup() < 4) {
            $return .= $this->core->getOutput()->renderTemplate(['grading', 'ElectronicGrader'], 'renderGradeInquiryPanel', $graded_gradeable, $can_inquiry);
        }

        return $return . <<<HTML
                                             </div>
                                         </div>
                                     </div>
                         		</div>
HTML;
    }

    /**
     * @param GradedGradeable $graded_gradeable
     * @param float $progress
     * @param bool $peer
     * @param string $sort
     * @param string $direction
     * @return string
     */
    public function renderNavigationBar(GradedGradeable $graded_gradeable, float $progress, bool $peer, $sort, $direction, $from, $limited_access_blind, $anon_mode, $blind_grading, bool $clustering_enabled = false, bool $clusters_exist = false, bool $ta_grading_cluster_mode = false, bool $is_clustered = false, int $cluster_student_count = 0, ?string $cluster_name = null) {
        $gradeable = $graded_gradeable->getGradeable();
        $isBlind = false;
        if (
            $this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER
            && $gradeable->getLimitedAccessBlind() === 2
        ) {
            $isBlind = true;
        }
        $home_url = $this->core->buildCourseUrl(['gradeable', $graded_gradeable->getGradeableId(), 'grading', 'details']) . '?' . http_build_query(['sort' => $sort, 'direction' => $direction]);

        $studentBaseUrl = $this->core->buildCourseUrl(['gradeable', $graded_gradeable->getGradeableId(), 'grading', 'grade']);

        // Setup urls for prev and next students
        $prev_student_url = $studentBaseUrl . '?' . http_build_query(['sort' => $sort, 'direction' => $direction, 'from' => $from, 'to' => 'prev']);
        $next_student_url = $studentBaseUrl . '?' . http_build_query(['sort' => $sort, 'direction' => $direction, 'from' => $from, 'to' => 'next']);

        $i_am_a_peer = false;
        if ($peer && $this->core->getUser()->getGroup() === 4) {
            $i_am_a_peer = true;
        }

        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/NavigationBar.twig", [
            "anon_mode" => $anon_mode,
            "peer_blind_grading" => $blind_grading,
            "progress" => $progress,
            "peer_gradeable" => $peer,
            "i_am_a_peer" => $i_am_a_peer,
            "limited_access_blind" => $limited_access_blind,
            "prev_student_url" => $prev_student_url,
            "next_student_url" => $next_student_url,
            "home_url" => $home_url,
            'regrade_panel_available' => $this->core->getUser()->getGroup() < 4,
            'grade_inquiry_pending' => $graded_gradeable->hasActiveGradeInquiry(),
            'discussion_based' => $graded_gradeable->getGradeable()->isDiscussionBased(),
            'submitter' => $graded_gradeable->getSubmitter(),
            'team_assignment' => $gradeable->isTeamAssignment(),
            'isBlind' => $isBlind,
            "clustering_enabled" => $clustering_enabled,
            "clusters_exist" => $clusters_exist,
            "ta_grading_cluster_mode" => $ta_grading_cluster_mode,
            "cluster_name" => $cluster_name,
            "cluster_size" => $cluster_student_count
        ]);
    }

    public function renderGradingPanelHeader(bool $isPeerPanel, bool $isPeerGrader, bool $isPeerAutograding, bool $isPeerRubric, bool $isPeerFiles, bool $isPeerSolutions, bool $isPeerDiscussion, bool $isStudentInfoPanel, bool $isDiscussionPanel, bool $isGradeInquiryPanel, bool $is_notebook, string $error_color, string $error_message, bool $isPeerParticipationPanel): string {
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/GradingPanelHeader.twig", [
            'isPeerPanel' => $isPeerPanel,
            'isPeerGrader' => $isPeerGrader,
            'isPeerAutograding' => $isPeerAutograding,
            'isPeerRubric' => $isPeerRubric,
            'isPeerFiles' => $isPeerFiles,
            'isPeerSolutions' => $isPeerSolutions,
            'isPeerDiscussion' => $isPeerDiscussion,
            'isStudentInfoPanel' => $isStudentInfoPanel,
            'isDiscussionPanel' => $isDiscussionPanel,
            'isGradeInquiryPanel' => $isGradeInquiryPanel,
            'is_notebook' => $is_notebook,
            "student_grader" => $this->core->getUser()->getGroup() === User::GROUP_STUDENT,
            "error_color" => $error_color,
            "error_message" => $error_message,
            'isPeerParticipationPanel' => $isPeerParticipationPanel
        ]);
    }

    /**
     * Render the Autograding Testcases panel
     * @param AutoGradedVersion|null $version_instance
     * @param bool $show_hidden_cases
     * @param GradedGradeable $graded_gradeable
     * @return string
     */


    public function renderAutogradingPanel(?AutoGradedVersion $version_instance, bool $show_hidden_cases, bool $ta_grading, GradedGradeable $graded_gradeable) {
        $this->core->getOutput()->addInternalJs('submission-page.js');
        $this->core->getOutput()->addInternalJs('drag-and-drop.js');
        $this->core->getOutput()->addVendorJs('bootstrap/js/bootstrap.bundle.min.js');
        $gradeable = $graded_gradeable->getGradeable();
        //get user id for regrading, if team assignment user id is the id of the first team member, team id and who id will be determined later
        if ($gradeable->isTeamAssignment()) {
            $id = $graded_gradeable->getSubmitter()->getTeam()->getMemberUsers()[0]->getId();
        }
        else {
            $id = $graded_gradeable->getSubmitter()->getId();
        }

        // TODO: this is duplicated in Homework View
        $version_data = array_map(function (AutoGradedVersion $version) {
            return [
                'points' => $version->getNonHiddenPoints(),
            ];
        }, $graded_gradeable->getAutoGradedGradeable()->getAutoGradedVersions());

        //sort array by version number after values have been mapped
        ksort($version_data);
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/AutogradingPanel.twig", [
            "version_instance" => $version_instance,
            "show_hidden_cases" => $show_hidden_cases,
            "highest_version" =>  $graded_gradeable->getAutoGradedGradeable()->getHighestVersion(),
            "max_submissions" => $gradeable->getAutogradingConfig()->getMaxSubmissions(),
            "is_vcs" => $gradeable->isVcs(),
            "gradeable_id" => $gradeable->getId(),
            "user_id" => $id,
            "active_version" => $active_version,
            "versions" => $version_data,
            'total_points' => $gradeable->getAutogradingConfig()->getTotalNonHiddenNonExtraCredit(),
            "can_regrade" => $this->core->getUser()->getGroup() === User::GROUP_INSTRUCTOR,
            "ta_grading" => $ta_grading
        ]);
    }

    /**
     * Render the discussion forum panel
     * @param int[] $threadIds
     * @param Submitter $submitter
     * @param bool $isTeam
     */
    public function renderDiscussionForum(array $threadIds, Submitter $submitter, bool $isTeam = false) {
        $posts_view = <<<HTML
            <span class="col grading_label">Discussion Posts</span>
HTML;

        $id = '';
        $submitters = [];
        if ($isTeam) {
            $submitters = explode(", ", $submitter->getTeam()->getMemberList());
            $id = $submitter->getTeam()->getId();
        }
        else {
            $id = $submitter->getId();
            $submitters = [$id];
        }
        $repo = $this->core->getCourseEntityManager()->getRepository(Thread::class);
        $threads = $repo->getThreadsForGrading($threadIds, $submitters);
        foreach ($threads as $thread) {
            if (count($thread->getPosts()) > 0) {
                $posts_view .= $this->core->getOutput()->renderTemplate('forum\ForumThread', 'generatePostList', $thread, false, "alpha", []);
            }
            else {
                $posts_view .= <<<HTML
                <h3 style="text-align: center;">No posts for thread id: {$thread->getId()}</h3> <br/>
HTML;
            }
            $posts_view .= <<<HTML
                    <a href="{$this->core->buildCourseUrl(['forum', 'threads', $thread->getId()])}" target="_blank" rel="noopener nofollow" class="btn btn-default btn-sm" style="margin-top:15px; text-decoration: none;" onClick="" data-testid="go-to-thread"> Go to thread</a>
                    <hr style="border-top:1px solid #999;margin-bottom: 5px;" /> <br/>
HTML;
        }

        if (count($threads) === 0) {
            $posts_view .= <<<HTML
                <h3 style="text-align: center;">No thread id specified.</h3> <br/>
HTML;
        }

        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/DiscussionForumPanel.twig", [
            "discussion_forum_content" => $posts_view
        ]);
    }

    /**
     * Replace the userId with the corresponding anon_id in the given file_path
     * @param string $file_path
     * @param string $g_id
     * @return string $anon_path
     */
    public function setAnonPath($file_path, $g_id) {
        $file_path_parts = explode("/", $file_path);
        $anon_path = "";
        for ($index = 1; $index < count($file_path_parts); $index++) {
            if ($index === 9) {
                $user_id[] = $file_path_parts[$index];
                if (!array_key_exists($user_id[0], $this->user_id_to_User_cache)) {
                    $this->user_id_to_User_cache[$user_id[0]] = $this->core->getQueries()->getUsersOrTeamsById($user_id)[$user_id[0]];
                }
                $user_or_team = $this->user_id_to_User_cache[$user_id[0]];
                $anon_id = $user_or_team->getAnonId($g_id);
                $anon_path = $anon_path . "/" . $anon_id;
            }
            else {
                $anon_path = $anon_path . "/" . $file_path_parts[$index];
            }
        }
        return $anon_path;
    }

    /**
     * Render the Submissions and Results Browser panel
     * @param GradedGradeable $graded_gradeable
     * @param int $display_version
     * @return string by reference
     */
    public function renderSubmissionPanel(GradedGradeable $graded_gradeable, int $display_version, bool $blind_grader, bool $anon_mode) {
        $add_files = function (&$files, $new_files, $start_dir_name, $graded_gradeable, bool $apply_peer_file_restriction = false) {
            $files[$start_dir_name] = [];
            $added_visible_file = false;
            $gradeable = $graded_gradeable->getGradeable();
            $user = $this->core->getUser();
            $is_restricted_peer_grader = $gradeable->hasPeerComponent() && ($user->getGroup() === User::GROUP_STUDENT || ($user->accessGrading() && !$this->core->getAccess()->checkGroupPrivilege($user->getGroup(), $gradeable->getMinGradingGroup())));
            $hidden_files = $graded_gradeable->getGradeable()->getHiddenFiles();
            if ($new_files) {
                foreach ($new_files as $file) {
                    if ($apply_peer_file_restriction && $is_restricted_peer_grader && $gradeable->getPeerFilesRestricted() && !$gradeable->canPeerViewFile($file['relative_name'])) {
                        continue;
                    }
                    $skipping = false;
                    foreach ($hidden_files as $file_regex) {
                        $file_regex = trim($file_regex);
                        if (fnmatch($file_regex, $file["name"]) && $this->core->getUser()->getGroup() > 3) {
                            $skipping = true;
                        }
                    }

                    $is_limited_access_grader = $this->core->getUser()->getGroup() === User::GROUP_LIMITED_ACCESS_GRADER;
                    $is_pdf = $graded_gradeable->getGradeable()->isPdfUpload();
                    $is_blind = $graded_gradeable->getGradeable()->getLimitedAccessBlind() === 2;

                    if (!$skipping && !($is_limited_access_grader && ($is_pdf || $is_blind) && $file['name'] === 'upload.pdf')) {
                        if ($start_dir_name === "submissions") {
                            $file["path"] = $this->setAnonPath($file["path"], $graded_gradeable->getGradeableId());
                        }
                        $path = explode('/', $file['relative_name']);
                        array_pop($path);
                        $working_dir = &$files[$start_dir_name];
                        foreach ($path as $dir) {
                            /** @var array $working_dir */
                            if (!isset($working_dir[$dir])) {
                                $working_dir[$dir] = [];
                            }
                            $working_dir = &$working_dir[$dir];
                        }
                        $working_dir[$file['name']] = $file['path'];
                        $added_visible_file = true;
                    }
                }
            }
            if ($is_restricted_peer_grader && !$added_visible_file) {
                unset($files[$start_dir_name]);
            }
        };
        $submissions = [];
        $results = [];
        $results_public = [];
        $checkout = [];
        $submissions_processed = [];
        $show_no_matching_peer_files_banner = false;

        $gradeable = $graded_gradeable->getGradeable();
        $user = $this->core->getUser();
        $is_restricted_peer_grader = $gradeable->hasPeerComponent() && ($user->getGroup() === User::GROUP_STUDENT || ($user->accessGrading() && !$this->core->getAccess()->checkGroupPrivilege($user->getGroup(), $gradeable->getMinGradingGroup())));
        $uas = FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'submissions', $graded_gradeable->getGradeableId(), $graded_gradeable->getSubmitter()->getId(), 'user_assignment_settings.json');
        $user_assignment_settings_path = $is_restricted_peer_grader ? null : $uas;

        // NOTE TO FUTURE DEVS: There is code around line 830 (ctrl-f openAll) which depends on these names,
        // if you change here, then change there as well
        // order of these statements matter I believe
        $display_version_instance = $graded_gradeable->getAutoGradedGradeable()->getAutoGradedVersionInstance($display_version);
        $isVcs = $graded_gradeable->getGradeable()->isVcs();
        if ($display_version_instance !==  null) {
            $meta_files = $display_version_instance->getMetaFiles();
            $files = $display_version_instance->getFiles();

            $gradeable = $graded_gradeable->getGradeable();
            $user = $this->core->getUser();

            $add_files($submissions, array_merge($meta_files['submissions'], $files['submissions']), 'submissions', $graded_gradeable, true);
            $add_files($checkout, array_merge($meta_files['checkout'], $files['checkout']), 'checkout', $graded_gradeable);
            $add_files($submissions_processed, $display_version_instance->getProcessedFiles(), 'submissions_processed', $graded_gradeable);
            $add_files($results, $display_version_instance->getResultsFiles(), 'results', $graded_gradeable);
            $add_files($results_public, $display_version_instance->getResultsPublicFiles(), 'results_public', $graded_gradeable);
            $show_no_matching_peer_files_banner = $is_restricted_peer_grader && $gradeable->getPeerFilesRestricted() && $submissions === [];
        }
        $student_grader = false;
        if ($this->core->getUser()->getGroup() === User::GROUP_STUDENT) {
            $student_grader = true;
        }
        $submitter_id = $graded_gradeable->getSubmitter()->getId();
        $anon_submitter_id = $graded_gradeable->getSubmitter()->getAnonId($graded_gradeable->getGradeableId());
        $user_ids[$anon_submitter_id] = $submitter_id;
        $user_assignment_settings_missing = $display_version_instance !== null && !file_exists($uas);
        $user_assignment_settings_unreadable = $display_version_instance !== null && file_exists($uas) && !is_readable($uas);
        $this->core->getOutput()->addModuleJs($this->core->getOutput()->timestampResource(FileUtils::joinPaths('pdf', 'pdfjs-shim.js'), 'js'));
        $this->core->getOutput()->addInternalJs(FileUtils::joinPaths('pdfjs', 'pdf.min.mjs'), 'vendor');
        $this->core->getOutput()->addInternalJs(FileUtils::joinPaths('pdfjs', 'pdf_viewer.mjs'), 'vendor');
        $this->core->getOutput()->addInternalJs(FileUtils::joinPaths('pdfjs', 'pdf.worker.min.mjs'), 'vendor');
        $this->core->getOutput()->addInternalCss('details.css');

        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/SubmissionPanel.twig", [
            "gradeable_id" => $graded_gradeable->getGradeableId(),
            "submitter_id" => $submitter_id,
            "student_grader" => $student_grader,
            "blind_grader" => $blind_grader,
            "anon_submitter_id" => $anon_submitter_id,
            "has_vcs_files" => $isVcs,
            "user_ids" => $user_ids,
            "submissions" => $submissions,
            "submissions_processed" => $submissions_processed,
            "checkout" => $checkout,
            "results" => $results,
            "results_public" => $results_public,
            "active_version" => $display_version,
            "anon_mode" => $anon_mode,
            "display_file_url" => $this->core->buildCourseUrl(['display_file']),
            "user_assignment_settings_path" => $user_assignment_settings_path,
            "user_assignment_settings_missing" => $user_assignment_settings_missing,
            "user_assignment_settings_unreadable" => $user_assignment_settings_unreadable,
            "show_no_matching_peer_files_banner" => $show_no_matching_peer_files_banner
        ]);
    }

    /**
     * @param GradedGradeable $graded_gradeable
     * @param AutoGradedVersion|null $display_version_instance
     * @return string
     */
    public function renderInformationPanel(GradedGradeable $graded_gradeable, $display_version_instance) {
        $gradeable = $graded_gradeable->getGradeable();
        $query = [];
        parse_str(parse_url($_SERVER["REQUEST_URI"], PHP_URL_QUERY), $query);
        unset($query["gradeable_version"]);
        $version_change_url = $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'grade']) . '?'
            . http_build_query($query) . '&gradeable_version=';
        $onChange = "versionChange('{$version_change_url}', this)";

        $tables = [];

        //Late day calculation
        if ($gradeable->isTeamAssignment()) {
            foreach ($graded_gradeable->getSubmitter()->getTeam()->getMemberUsers() as $team_member) {
                $tables[] = LateDaysTableController::renderLateTable($this->core, $team_member, $gradeable->getId());
            }
        }
        else {
            $tables[] = LateDaysTableController::renderLateTable($this->core, $graded_gradeable->getSubmitter()->getUser(), $gradeable->getId());
        }

        if ($display_version_instance === null) {
            $display_version = 0;
            $submission_time = null;
        }
        else {
            $display_version = $display_version_instance->getVersion();
            $submission_time = $display_version_instance->getSubmissionTime();
        }

        // TODO: this is duplicated in Homework View
        $version_data = array_map(function (AutoGradedVersion $version) use ($gradeable) {
            return [
                'points' => $version->getNonHiddenPoints(),
                'days_late' => $gradeable->isStudentSubmit() && $gradeable->hasDueDate() ? $version->getDaysLate() : 0
            ];
        }, $graded_gradeable->getAutoGradedGradeable()->getAutoGradedVersions());

        //sort array by version number after values have been mapped
        ksort($version_data);

        $submitter_id = $graded_gradeable->getSubmitter()->getId();
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();
        $new_version = $display_version === $active_version ? 0 : $display_version;

        $this->core->getOutput()->addInternalCss('latedaystableplugin.css');

        return $this->core->getOutput()->renderTwigTemplate("Vue.twig", [
            "type" => "component",
            "name" => "StudentInformationPanel",
            "args" => [
                "submissionTime" => $submission_time,
                "submitter" => $graded_gradeable->getSubmitter(),
                "teamAssignment" => $gradeable->isTeamAssignment(),
                "displayVersion" => $display_version,
                "highestVersion" => $graded_gradeable->getAutoGradedGradeable()->getHighestVersion(),
                "activeVersion" => $active_version,
                "onChange" => $onChange,
                "tables" => $tables,
                "versions" => $version_data,
                'totalPoints' => $gradeable->getAutogradingConfig()->getTotalNonHiddenNonExtraCredit(),
                "csrfToken" => $this->core->getCsrfToken(),
                "updateVersionUrl" => $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'version', $new_version])
                    . '?' . http_build_query(['ta' => 'true', 'who' => $submitter_id])
            ]
        ]);
    }

    /**
     * Render the Grading Rubric panel
     * @param GradedGradeable $graded_gradeable
     * @param int $display_version
     * @param bool $can_verify
     * @param bool $show_verify_all
     * @param bool $show_silent_edit
     * @return string
     */
    public function renderRubricPanel(GradedGradeable $graded_gradeable, int $display_version, bool $can_verify, bool $show_verify_all, bool $show_silent_edit, bool $is_peer_grader, bool $ta_grading_cluster_mode = false, bool $is_clustered = false, int $cluster_student_count = 0, ?string $grading_time_session_id = null) {
        $return = "";
        $student_anon_ids = [];
        $gradeable = $graded_gradeable->getGradeable();
        if ($gradeable->isTeamAssignment()) {
            $team = $this->core->getQueries()->getTeamById($graded_gradeable->getSubmitter()->getId());
            foreach ($team->getMemberUsers() as $user) {
                $student_anon_ids[] = $user->getAnonId($gradeable->getId());
            }
        }
        else {
            $student_anon_ids[] = $graded_gradeable->getSubmitter()->getAnonId($graded_gradeable->getGradeableId());
        }
        // Disable grading if the requested version isn't the active one
        $grading_disabled = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion() === 0
            || $display_version !== $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();

        $version_conflict = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion() !== $display_version;
        $has_active_version = $graded_gradeable->getAutoGradedGradeable()->hasActiveVersion();
        $has_submission = $graded_gradeable->getAutoGradedGradeable()->hasSubmission();
        $has_overridden_grades = !$is_peer_grader && $graded_gradeable->hasOverriddenGrades();
        $show_clear_conflicts = false;
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();
        $ta_graded_gradeable = $graded_gradeable->getTaGradedGradeable();
        $current_user = $this->core->getUser();
        if ($ta_graded_gradeable !== null) {
            foreach ($gradeable->getComponents() as $component) {
                if ($component->isPeerComponent()) {
                    $graded_component = $ta_graded_gradeable->getGradedComponent($component, $current_user);
                    if ($graded_component !== null && $graded_component->getGradedVersion() !== $active_version) {
                        $show_clear_conflicts = true;
                        break;
                    }
                }
                elseif (!$is_peer_grader) {
                    $graded_component_container = $ta_graded_gradeable->getGradedComponentContainer($component);
                    if ($graded_component_container === null) {
                        continue;
                    }
                    foreach ($graded_component_container->getGradedComponents() as $graded_component) {
                        if ($graded_component->getGradedVersion() !== $active_version) {
                            $show_clear_conflicts = true;
                            break 2;
                        }
                    }
                }
            }
        }

        $is_withdrawn_student = !$gradeable->isTeamAssignment() && $graded_gradeable->getSubmitter()->getUser()->getRegistrationType() === "withdrawn";

        return $return . $this->core->getOutput()->renderTwigTemplate("grading/electronic/RubricPanel.twig", [
                "gradeable" => $gradeable,
                "student_anon_ids" => $student_anon_ids,
                "anon_id" => $graded_gradeable->getSubmitter()->getAnonId($graded_gradeable->getGradeableId()),
                "gradeable_id" => $gradeable->getId(),
                "is_ta_grading" => $gradeable->isTaGrading(),
                "show_verify_all" => $show_verify_all,
                "can_verify" => $can_verify,
                "verifier_id" => '',
                "grading_disabled" => $grading_disabled,
                "has_submission" => $has_submission,
                "has_overridden_grades" => $has_overridden_grades,
                "has_active_version" => $has_active_version,
                "ta_grading_cluster_mode" => $ta_grading_cluster_mode,
                "is_clustered" => $is_clustered,
                "cluster_student_count" => $cluster_student_count,
                "version_conflict" => $version_conflict,
                "show_silent_edit" => $show_silent_edit,
                "show_clear_conflicts" => $show_clear_conflicts,
                "student_grader" => $this->core->getUser()->getGroup() === User::GROUP_STUDENT,
                "grader_id" => $this->core->getUser()->getId(),
                "display_version" => $display_version,
                "allow_custom_marks" => $gradeable->getAllowCustomMarks(),
                "is_peer_grader" => $is_peer_grader,
                "is_withdrawn_student" => $is_withdrawn_student,
                "ta_grading_time_session_id" => $grading_time_session_id,
                "ta_grading_time_close_url" => $grading_time_session_id === null ? null : $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'time', 'close']),
                "ta_grading_time_activity_url" => $grading_time_session_id === null ? null : $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'time', 'activity']),
                "ta_grading_time_start_url" => $grading_time_session_id === null ? null : $this->core->buildCourseUrl(['gradeable', $gradeable->getId(), 'grading', 'time', 'start']),
                "ta_grading_time_anon_id" => $graded_gradeable->getSubmitter()->getAnonId($gradeable->getId()),
                "csrf_token" => $this->core->getCsrfToken()
            ]);
    }

    /**
     * @param Gradeable $gradeable
     * @param array $solution_array
     * @param array $submitter_itempool_map
     * @return string
     */
    public function renderSolutionTaNotesPanel($gradeable, $solution_array, $submitter_itempool_map) {
        $is_student = $this->core->getUser()->getGroup() === User::GROUP_STUDENT;
        $r_components = $gradeable->getComponents();
        $solution_components = [];
        foreach ($r_components as $key => $value) {
            if ($value->isPeerComponent() || !$is_student) {
                $id = $value->getId();
                $solution_components[] = [
                    'id' => $id,
                    'title' => $value->getTitle(),
                    'isFirstEdit' => !isset($solution_array[$id]),
                    'author' => isset($solution_array[$id]) ? $solution_array[$id]['author'] : '',
                    'solutionNotes' => isset($solution_array[$id]) ? $solution_array[$id]['solution_notes'] : '',
                    'editedAt' => isset($solution_array[$id])
                        ? DateUtils::convertTimeStamp(
                            $this->core->getUser(),
                            $solution_array[$id]['edited_at'],
                            $this->core->getConfig()->getDateTimeFormat()->getFormat('solution_ta_notes')
                        ) : null,
                    'isItempoolLinked' => $value->getIsItempoolLinked(),
                    'itempoolItem' => $value->getItempool() === "" ? "" : $submitter_itempool_map[$value->getItempool()]
                ];
            }
        }
        return $this->core->getOutput()->renderTwigTemplate("Vue.twig", [
            'type' => 'component',
            'name' => 'SolutionPanel',
            'args' => [
                'gradeableId' => $gradeable->getId(),
                'solutionComponents' => $solution_components,
                'currentUserId' => $this->core->getUser()->getId(),
            ]
        ]);
    }

    /**
     * Render the Grading Rubric panel
     * @param GradedGradeable $graded_gradeable
     * @param int $display_version
     * @return string
     */
    public function renderPeerPanel(GradedGradeable $graded_gradeable, int $display_version) {
        $gradeable = $graded_gradeable->getGradeable();

        $grading_disabled = true;

        $version_conflict = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion() !== $display_version;
        $has_active_version = $graded_gradeable->getAutoGradedGradeable()->hasActiveVersion();
        $has_submission = $graded_gradeable->getAutoGradedGradeable()->hasSubmission();
        $has_overridden_grades = $graded_gradeable->hasOverriddenGrades();

        $has_peer_version_conflict = false;
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();
        $ta_graded_gradeable = $graded_gradeable->getOrCreateTaGradedGradeable();
        foreach ($gradeable->getPeerComponents() as $component) {
            $graded_component_container = $ta_graded_gradeable->getGradedComponentContainer($component);
            if ($graded_component_container === null) {
                continue;
            }
            foreach ($graded_component_container->getGradedComponents() as $graded_component) {
                if ($graded_component->getGradedVersion() !== $active_version) {
                    $has_peer_version_conflict = true;
                    break 2;
                }
            }
        }

        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/PeerPanel.twig", [
                "gradeable_id" => $gradeable->getId(),
                "is_ta_grading" => $gradeable->isTaGrading(),
                "submitter_id" => $graded_gradeable->getSubmitter()->getId(),
                "anon_id" => $graded_gradeable->getSubmitter()->getAnonId($graded_gradeable->getGradeableId()),
                "csrf_token" => $this->core->getCsrfToken(),
                "has_peer_version_conflict" => $has_peer_version_conflict,
                "grading_disabled" => $grading_disabled,
                "has_submission" => $has_submission,
                "has_overridden_grades" => $has_overridden_grades,
                "has_active_version" => $has_active_version,
                "version_conflict" => $version_conflict,
                "grader_id" => $this->core->getUser()->getId(),
                "display_version" => $display_version
            ]);
    }


    /**
     * Render the peer component editing panel
     *
     * @param GradedGradeable $graded_gradeable
     * @return string
     */
    public function renderPeerEditMarksPanel(GradedGradeable $graded_gradeable) {
        $gradeable = $graded_gradeable->getGradeable();
        $submitter = $graded_gradeable->getSubmitter()->getId();
        $active_version = $graded_gradeable->getAutoGradedGradeable()->getActiveVersion();
        $peers_to_list = $this->core->getQueries()->getPeerGradingAssignmentForSubmitter($gradeable->getId(), $submitter);
        if ($gradeable->isTeamAssignment()) {
            $team = $this->core->getQueries()->getTeamById($submitter);
            foreach ($team->getMemberUserIds() as $student_id) {
                $peers_to_list = array_merge(
                    $peers_to_list,
                    $this->core->getQueries()->getPeerGradingAssignmentForSubmitter($gradeable->getId(), $student_id)
                );
            }
        }
        $peers_to_list = array_values(array_unique($peers_to_list));
        $components_details_array = [];
        $component_scores = [];
        $marks = [];
        $peer_names = [];
        $peer_details = [
            "graders" => [],
            "marks_assigned" => [],
            "graded_versions" => [],
            "version_conflicts" => []
        ];
        foreach ($peers_to_list as $peer) {
            $peer_user = $this->core->getQueries()->getUsersById([$peer])[$peer];
            $peer_names[$peer] = $peer_user->getDisplayedGivenName() . ' ' . $peer_user->getDisplayedFamilyName() . ' (' . $peer . ')';
        }
        $ta_graded_gradeable = $graded_gradeable->getOrCreateTaGradedGradeable();
        foreach ($gradeable->getComponents() as $component) {
            if (!$component->isPeerComponent()) {
                continue;
            }
            $component_id = $component->getId();
            foreach ($peers_to_list as $peer) {
                $peer_user = $this->core->getQueries()->getUsersById([$peer])[$peer];
                $graded_component = $ta_graded_gradeable->getGradedComponent($component, $peer_user);
                if ($graded_component === null) {
                    continue;
                }
                $graded_version = $graded_component->getGradedVersion();
                $peer_details["graders"][$component_id][] = $peer;
                $peer_details["marks_assigned"][$component_id][$peer] = $graded_component->getMarkIds();
                $peer_details["graded_versions"][$component_id][$peer] = $graded_version;
                $peer_details["version_conflicts"][$component_id][$peer] = $graded_version !== $active_version;
                $component_scores[$component_id][$peer] = $graded_component->getTotalScore() ?? 0;
            }
            $component_details["title"] = $component->getTitle();
            $component_details["marks"] = [];
            $component_details["max"] = $component->getMaxValue();
            $component_details["id"] = strval($component_id);
            $component_details["extra_credit"] = $component->isExtraCredit();
            foreach ($component->getMarks() as $mark) {
                $mark_id = $mark->getId();
                $component_details["marks"][] = $mark_id;
                $marks[$mark_id]["title"] = $mark->getTitle();
                $marks[$mark_id]["points"] = $mark->getPoints();
            }
            $components_details_array[] = $component_details;
        }
        return $this->core->getOutput()->renderTwigTemplate(
            "grading/electronic/EditPeerComponentsForm.twig",
            [
                "gradeable_id" => $gradeable->getId(),
                "peers" => $peers_to_list,
                "peer_names" => $peer_names,
                "submitter_id" => $submitter,
                "peer_details" => $peer_details,
                "components" => $components_details_array,
                "csrf_token" => $this->core->getCsrfToken(),
                "component_scores" => $component_scores,
                "marks" => $marks,
                "active_version" => $active_version
            ]
        );
    }

    /**
     * Render the Peer Participation panel
     *
     * @param GradedGradeable $graded_gradeable
     * @param bool $anonymize Show anonymous IDs instead of real user IDs
     * @return string
     */
    public function renderPeerParticipationPanel(GradedGradeable $graded_gradeable, bool $anonymize = false): string {
        $submitter = $graded_gradeable->getSubmitter();
        $entries = [];
        $ungraded = [];
        $assigned_count = 0;
        $graded_count = 0;
        $partial_count = 0;
        $peer_component_count = count(array_filter(
            $graded_gradeable->getGradeable()->getComponents(),
            fn ($component) => $component->isPeerComponent()
        ));
        if (!$submitter->isTeam()) {
            $gradeable_id = $graded_gradeable->getGradeable()->getId();
            $participation = $this->core->getQueries()->getPeerParticipationForGrader(
                $submitter->getId(),
                $gradeable_id
            );
            // Students this student was assigned to peer grade but has not graded anything for
            $graded_ids = array_map('strval', array_keys($participation));
            $assigned_ids = array_values(array_unique($this->core->getQueries()->getPeerAssignment($gradeable_id, $submitter->getId())));
            $ungraded_ids = array_values(array_diff($assigned_ids, $graded_ids));
            sort($ungraded_ids);
            $assigned_count = count($assigned_ids);
            // A student only counts as graded once every peer component has been graded
            foreach ($assigned_ids as $assigned_id) {
                if (isset($participation[$assigned_id])) {
                    if (count($participation[$assigned_id]['components']) >= $peer_component_count) {
                        $graded_count++;
                    }
                    else {
                        $partial_count++;
                    }
                }
            }

            $user_ids = array_merge($graded_ids, $ungraded_ids);
            if ($user_ids !== []) {
                // One batched query for both modes
                $anon_ids = $this->core->getQueries()->getAnonId($user_ids, $gradeable_id);
                $grade_url = $this->core->buildCourseUrl(['gradeable', $gradeable_id, 'grading', 'grade']);
                $student_link = static function (string $user_id) use ($anon_ids, $anonymize, $grade_url): array {
                    $anon_id = $anon_ids[$user_id] ?? null;
                    return [
                        'display_id' => $anonymize ? ($anon_id ?? 'Unknown') : $user_id,
                        'grade_url' => $anon_id !== null
                            ? $grade_url . '?' . http_build_query(['who_id' => $anon_id])
                            : null,
                    ];
                };
                foreach ($participation as $user_id => $data) {
                    $graded_id = (string) $user_id;
                    // A student can have graded someone who was later unassigned from them
                    $entries[] = array_merge($data, $student_link($graded_id), [
                        'assigned' => in_array($graded_id, $assigned_ids, true),
                        'fully_graded' => count($data['components']) >= $peer_component_count,
                    ]);
                }
                foreach ($ungraded_ids as $user_id) {
                    $ungraded[] = $student_link($user_id);
                }
                if ($anonymize) {
                    $by_display_id = static fn (array $a, array $b): int => strcmp($a['display_id'], $b['display_id']);
                    usort($entries, $by_display_id);
                    usort($ungraded, $by_display_id);
                }
            }
        }
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/PeerParticipationPanel.twig", [
            'participation' => $entries,
            'ungraded' => $ungraded,
            'assigned_count' => $assigned_count,
            'graded_count' => $graded_count,
            'partial_count' => $partial_count,
            'peer_component_count' => $peer_component_count,
            'is_team' => $submitter->isTeam()
        ]);
    }

    /**
     * Render the Grade Inquiry panel
     * @param GradedGradeable $graded_gradeable
     * @param bool $can_inquiry
     * @return string
     */
    public function renderGradeInquiryPanel(GradedGradeable $graded_gradeable, bool $can_inquiry) {
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/GradeInquiryPanel.twig", [
            "graded_gradeable" => $graded_gradeable,
            "can_inquiry" => $can_inquiry
        ]);
    }

    public function popupStudents() {
        return $this->core->getOutput()->renderTwigTemplate("grading/electronic/ReceivedMarkForm.twig");
    }

    public function popupMarkConflicts() {
        return $this->core->getOutput()->renderTwigTemplate('grading/electronic/MarkConflictPopup.twig');
    }

    public function popupSettings() {
        return $this->core->getOutput()->renderTwigTemplate("grading/SettingsForm.twig");
    }


    public function renderNotebookPanel(array $notebook, array $testcase_messages, array $image_data, string $gradeable_id, int $highest_version, array $old_files, string $student_id, bool $is_timed, int $allowed_minutes): string {
        return $this->core->getOutput()->renderTwigTemplate(
            "grading/electronic/NotebookPanel.twig",
            [
            "notebook" => $notebook,
            "testcase_messages" => $testcase_messages,
            "image_data" => $image_data,
            'numberUtils' => new class () {
                /**
                 * @return array<int,int>
                 */
                //needed to show student multiple choices in random order
                public function getRandomIndices(int $array_length, string $student_id, string $gradeable_id): array {
                    return NumberUtils::getRandomIndices($array_length, '' . $student_id . $gradeable_id);
                }
            },
            "student_id" => $student_id,
            "gradeable_id" => $gradeable_id,
            "highest_version" => $highest_version,
            'max_file_size' => Utils::returnBytes(ini_get('upload_max_filesize')),
            "old_files" => $old_files,
            "is_grader_view" => true,
            "max_file_uploads" => ini_get('max_file_uploads'),
            "is_timed" => $is_timed,
            "allowed_minutes" => $allowed_minutes
            ]
        );
    }
}
