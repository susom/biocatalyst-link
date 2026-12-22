<?php
namespace Stanford\BioCatalyst;
/** @var \Stanford\BioCatalyst\BioCatalyst $module */

/**

    Copyright 2020 Stanford University School of Medicine

    Licensed under the Apache License, Version 2.0 (the "License");
    you may not use this file except in compliance with the License.
    You may obtain a copy of the License at

    http://www.apache.org/licenses/LICENSE-2.0

    Unless required by applicable law or agreed to in writing, software
    distributed under the License is distributed on an "AS IS" BASIS,
    WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
    See the License for the specific language governing permissions and
    limitations under the License.

**/

/**
 * Class BioCatalyst
 *
 * This is the main class that is called when the an API request is received for the BioCatalyst module. This class will perform
 * the following checks:
 *
 *  1) Ensure the shared secret in the API call matches the shared secret stored in the System Configuation
 *  2) Ensure the IP address falls in one of the ranges specified in the System Configuration.
 *  3) Make sure all required parameters have been supplied
 *
 * If all the requirements are satisfied, the request is processed.qq
 *
 * The are 4 possible requests:
 *  1) Retrieve user rights ('data_export_tool', 'reports') for users specified in the request.  All projects that have
 *      enabled the Access to Reports in the project configuration will be checked.
 *  2) Retrieve a list of reports for the user specified in the request.  Only one user is allowed at a time. The report ID
 *      and report name will be retrieved for each project that is enabled when the user has data_export_tool and reports rights.
 *  3) Retrieve the data for a report specified by the project_id and report_id. The user must have data_export_tool and reports
 *      user privileges for the specified project/report.
 *  4) Retrieve meta data on a specified report. A list of meta data will be returned on each report column.  The data returned is
 *      form_name, field_name, field_order, field_label, field_type, field_options, field_validation.
 *
 * @package Stanford\BioCatalyst
 */

require_once("emLoggerTrait.php");

use REDCap;
use UserRights;
use ExternalModules\AbstractExternalModule;


class BioCatalyst extends AbstractExternalModule
{
    use emLoggerTrait;


    // System settings
    private $api_token;

    // Request Parameters
    public $token, $project_id, $request, $users, $report_id, $raw_data;

    static $user_rights_to_export = array('data_export_tool', 'reports'); // ('data_access_groups');

    // Performance
    private $ts_start;


    /**
     * This function wraps the handling of all API requests
     *
     * @return array|bool|false|string
     */
    public function parseRequest()
    {
        // LOG START TIME
        $this->ts_start = microtime(true);

        // CONVERT RAW POST TO PHP POST
        if (empty($_POST)) {
            $decoded = json_decode(file_get_contents('php://input'), true);
            if (is_array($decoded)) {
                $_POST = $decoded;
            }
        }

        // FILTER BY IP
        $this->applyIpFilter();

        // PARSE POST PARAMETERS
        $this->token      = empty($_POST['token'])      ? null : $_POST['token'];
        $this->request    = empty($_POST['request'])    ? null : $_POST['request'];
        $this->users      = empty($_POST['user'])       ? null : array_filter(array_map('trim', explode(',', strtolower($_POST['user']))));
        $this->project_id = empty($_POST['project_id']) ? ""   : intval($_POST['project_id']);
        $this->report_id  = empty($_POST['report_id'])  ? ""   : intval($_POST['report_id']);

        // sanitize user name inputs
        if($this->users){
            $this->users = filter_var_array($this->users, FILTER_SANITIZE_STRING);
        }    

        // Check to see if raw data is desired: ['raw_data'] = 1
        // Default is to return field labels for radios, checkboxes, dropdowns, etc.
        $this->raw_data   = empty($_POST['raw_data']) ? false : (intval($_POST['raw_data']) === 1 ? true : false);

        // VERIFY TOKEN
        $this->api_token = $this->getSystemSetting('biocatalyst-api-token');
        if (
            !is_string($this->token) ||
            $this->token === '' ||
            !is_string($this->api_token) ||
            $this->api_token === '' ||
            !hash_equals($this->api_token, $this->token)
        ) {
            $this->returnError("Invalid API Token", 401);
        }

        // If all checks are satisfied, process the request.
        $this->performRequest();
    }


    /**
     * All checks were satisfied, perform the actual request.
     *
     * @return array|bool|false|string
     */
    public function performRequest() {
        $this->emDebug("performing Request $this->request", $this->users, $this->project_id, $this->report_id);

        $result = array();

        switch($this->request) {
            case "users":
                // Validate users
                if (empty($this->users)) $this->returnError("Missing required user");
                foreach ($this->users as $user) {
                    // Get all projects and the user's rights in those projects for reports
                    $result[] = $this->getProjectUserRights($user);
                }
                break;

            case "reports":
                // Validate

                if (empty($this->users)) $this->returnError("Missing required user");
                if (count($this->users) > 1) $this->returnError("Only one user at a time");
                if (empty($this->project_id)) $this->returnError("Missing required project_id");

                $user = $this->users[0];

                //RECAP class looks for constant USERID to honor specific user priveleges
                define("USERID",$user);

                if (empty($this->report_id)) {

                    // Retrieve all reports for this user in all projects who have enabled the Access Reports in the project configuration
                    $result = $this->getProjectReports($this->project_id, $user);
                } else {

                    // Retrieve the specified report given the report_id
                    $result = $this->getReport($this->project_id, $user, $this->report_id);
                }
                break;

            case "columns":
                // Validate
                if (empty($this->users)) $this->returnError("Missing required user");
                if (count($this->users) > 1) $this->returnError("Only one user at a time");
                $user = $this->users[0];

                if (empty($this->project_id)) $this->returnError("Missing required project_id");
                if (empty($this->report_id)) $this->returnError("Missing required report id");
                // Retrieve the report field metadata
                $result = $this->getReportColumns($this->project_id, $user, $this->report_id);
               break;

            default:
                $this->returnError("Invalid Request");
                break;
        }

        $duration = round((microtime(true) - $this->ts_start) * 1000, 1);

        $this->emDebug("Request Duration", $duration);

        // Output Results
        header("Content-type: application/json");
        echo json_encode($result);
    }


    /**
     * Apply the IP filter if set. If the IP address is not specified in the system IP ranges, send an email to the
     * alert email address (also specified in the system configuration).
     *
     * @return null
     */
    function applyIpFilter() {

        $ip_addr = isset($_SERVER['REMOTE_ADDR']) ? trim($_SERVER['REMOTE_ADDR']) : '';
        $this->emDebug("Biocatalyst Report API - Incoming IP address: " . $ip_addr);

        // APPLY IP FILTER
        $ip_filter = $this->getSystemSetting('ip');
        if (!empty($ip_filter) && !empty($ip_filter[0])) {
            // Allow verified internal self-callbacks generated by getReport()
            if ($this->isValidInternalCallback()) {
                return;
            }

            $isValid = false;
            foreach ($ip_filter as $filter) {
                if (self::ipCIDRCheck($filter, $ip_addr)) {
                    $isValid = true;
                    break;
                }
            }
            // Exit - invalid IP
            if (!$isValid) {
                $subject = "Unauthorized IP trying to access Biocatalyst Reports";
                $body = "IP address $ip_addr is trying to access Biocatalyst Reports and is not in the approved IP range.";

                // Send email to designated user if IP is invalid
                $emailTo = $this->getSystemSetting('alert-email');
                if (!empty($emailTo)) {
                    $emailFrom = $emailTo;
                    $status = REDCap::email($emailTo, $emailFrom, $subject, $body);
                }

                // Return error
                $this->emError($subject, $body);
                $this->returnError("Invalid source IP", 403);
            }
        }
    }


    /**
     * Derive the domain-separated HMAC key used for internal getReport() self-callbacks.
     *
     * @return string|null
     */
    private function getInternalCallbackKey() {
        global $salt;
        if (!is_string($salt) || $salt === '') {
            return null;
        }
        return hash_hmac('sha256', 'biocatalyst_internal_callback', $salt);
    }


    /**
     * Sign an internal getReport() self-callback payload.
     *
     * @param int $project_id
     * @param int $report_id
     * @return array|null
     */
    private function createInternalCallbackFields($project_id, $report_id) {
        $key = $this->getInternalCallbackKey();
        if ($key === null) {
            return null;
        }
        $ts = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $payload = $ts . '|' . $nonce . '|' . intval($project_id) . '|' . intval($report_id);
        $sig = hash_hmac('sha256', $payload, $key);

        return array(
            'internal_callback_ts' => $ts,
            'internal_callback_nonce' => $nonce,
            'internal_callback_sig' => $sig
        );
    }


    /**
     * Verify a short-lived HMAC-signed internal self-callback generated by getReport().
     *
     * @return bool
     */
    private function isValidInternalCallback() {
        $key = $this->getInternalCallbackKey();
        if ($key === null) {
            return false;
        }

        if (
            !isset($_GET['pid']) || (!is_string($_GET['pid']) && !is_int($_GET['pid'])) || !ctype_digit((string)$_GET['pid']) ||
            !isset($_POST['request']) || $_POST['request'] !== 'reports' ||
            !isset($_POST['project_id']) || (!is_string($_POST['project_id']) && !is_int($_POST['project_id'])) || !ctype_digit((string)$_POST['project_id']) ||
            !isset($_POST['report_id']) || (!is_string($_POST['report_id']) && !is_int($_POST['report_id'])) || !ctype_digit((string)$_POST['report_id']) ||
            !isset($_POST['internal_callback_ts']) || !is_string($_POST['internal_callback_ts']) || !ctype_digit($_POST['internal_callback_ts']) ||
            !isset($_POST['internal_callback_nonce']) || !is_string($_POST['internal_callback_nonce']) || !preg_match('/^[0-9a-f]{32}$/', $_POST['internal_callback_nonce']) ||
            !isset($_POST['internal_callback_sig']) || !is_string($_POST['internal_callback_sig']) || !preg_match('/^[0-9a-f]{64}$/', $_POST['internal_callback_sig'])
        ) {
            return false;
        }

        $project_id = (int)$_POST['project_id'];
        $report_id = (int)$_POST['report_id'];
        if ($project_id <= 0 || $report_id <= 0 || (int)$_GET['pid'] !== $project_id) {
            return false;
        }

        $ts = (int)$_POST['internal_callback_ts'];
        if (abs(time() - $ts) > 30) {
            return false;
        }

        $payload = $_POST['internal_callback_ts'] . '|' . $_POST['internal_callback_nonce'] . '|' . $project_id . '|' . $report_id;
        $expected_sig = hash_hmac('sha256', $payload, $key);

        return hash_equals($expected_sig, $_POST['internal_callback_sig']);
    }


    /**
     * Return an error message and exit
     *
     * @param string    $error_message
     * @param int       $http_code
     */
    function returnError($error_message, $http_code=404) {
        header("Content-type: application/json");
        http_response_code($http_code);
        echo json_encode(["error" => $error_message]);

        $this->emError($error_message);
        exit();
    }


    /**
     * Get all projects that have the Access Reports checkbox selected in the project configuration. For each project
     * retrieved that the user has access, the user rights are retrieved.
     *
     * Return an array of projects and rights (data_export_tool and rights) for the user.
     *
     * @param $user
     * @return array
     */
    function getProjectUserRights($user) {
        $projects = $this->getEnabledProjects();
        //$this->emDebug("Enabled projects: " . json_encode($projects) . ", user " . $user);

        $proj_rights = array();
        foreach ($projects as $project) {
            $project_id = $project['project_id'];
            $project_title = $project['app_title'];
            $user_rights = UserRights::getPrivileges($project_id, $user);

            if (isset($user_rights[$project_id][$user])) {
                // User has rights - lets filter list to those we want
                $rights = array_intersect_key($user_rights[$project_id][$user], array_flip(self::$user_rights_to_export));
                $proj_rights[] = array(
                    "project_id" => $project_id,
                    "project_title" => $project_title,
                    "rights" => $rights
                );
            }
        }

        $results = array(
            "user" => $user,
            "projects" => $proj_rights
        );

        return $results;
    }


    /**
     * Verify user rights for data export
     *
     * @param $project_id
     * @param $user
     * @return bool true/false
     */
    function verifyExportRights($project_id, $user) {
        // Retrieve user rights
        $user_rights = UserRights::getPrivileges($project_id,  $user);

        // Error if insufficient permissions
        if (!isset($user_rights[$project_id][$user]) || $user_rights[$project_id][$user]["data_export_tool"] == '0' || $user_rights[$project_id][$user]["reports"] != '1') {
            return false;
        }
        return true;
    }


    /**
     * Retrieve the list of reports for the specified project that this user has access to.
     *
     * Return array of report_id and report_name for the specified project id.
     *
     * @param $user
     * @param $project_id
     * @return array
     */
    function getProjectReports($project_id, $user) {

        // Retrieve user rights
        if (! $this->verifyExportRights($project_id, $user) ) $this->returnError("NOT AUTHORIZED: User $user trying to get report list for project $project_id");

        // If this person has export and reports rights, find the report ids for this project
        $reports = array();

        // Get all reports for the specified biocatalyst project, excluding those which are within projects
        // configured to restrict the allowed reports, except those in such projects flagged to be allowed.
        //
        // NOTE: Projects which do not have a "Restrict reports?" flag set will permit all reports to export.

        $sql=   "select report_id,title from 
                (select rr.report_id
                    ,rr.title
                    ,restricted.are_reports_restricted
                    ,JSON_CONTAINS(bcreports.allowed_reports,CONCAT('\"',cast(rr.report_id as char(10)),'\"'),'$') as is_report_allowed
                    ,case 
                        when restricted.are_reports_restricted='no' then '1' 
                        when restricted.are_reports_restricted='yes' then JSON_CONTAINS(bcreports.allowed_reports,CONCAT('\"',cast(rr.report_id as char(10)),'\"'),'$')  
                        else 1 
                    END as do_permit_this_report
                        from redcap_external_modules rem
                        left join redcap_external_module_settings rems on rem.external_module_id = rems.external_module_id
                        left join redcap_reports rr on rems.project_id = rr.project_id
                        LEFT JOIN (select external_module_id,project_id,value as allowed_reports from redcap_external_module_settings where `key`='allowed_reports' and project_id=" . intval($project_id) . ") as bcreports 
                            ON rems.project_id=bcreports.project_id and rems.external_module_id=bcreports.external_module_id
                        LEFT JOIN (select external_module_id,project_id,value as are_reports_restricted from redcap_external_module_settings where `key`='are_reports_restricted' and project_id=" . intval($project_id) . ") as restricted 
                            ON rems.project_id=bcreports.project_id and rems.external_module_id=bcreports.external_module_id
                        where rem.directory_prefix = 'biocatalyst_link'
                        and rems.key = 'biocatalyst-enabled'
                        and rems.value = 'true'
                        and rr.project_id = " . intval($project_id) . "
                    ) as report_list
                where do_permit_this_report='1'";

                $q = $this->query($sql);
        while ($row = db_fetch_assoc($q)) {
            $reports[] = $row;
        }

        // Send back the list of report_ids that this person has access to.
        $results = array("project_id" => $project_id,
                          "reports" => $reports);
        return $results;
    }


    /**
     * Retrieve the actual report data.  Since the API call to this module does not specify a project ID in the URL, we may not
     * be project context.  First, a check is made to see if we are in project context and if not, add the pid to the URL and call
     * the service.php which will recall these functions in project context.
     *
     * Return an array of report data.
     *
     * @param $user
     * @param $project_id
     * @param $report_id
     * @return array|bool
     * @throws
     */
    function getReport($project_id, $user, $report_id) {

        // Verify permissions
        if (! $this->verifyExportRights($project_id, $user) ) $this->returnError("NOT AUTHORIZED: User $user trying to get report $report_id for project $project_id");

        // Check to make sure this report belongs to this project
        if (! $this->checkReportInProject($project_id, $report_id) ) $this->returnError("NOT AUTHORIZED: Report $report_id is not part of project $project_id");

        // Enforce project-level allowed_reports restriction when enabled
        if (! $this->isReportAllowed($project_id, $report_id) ) $this->returnError("NOT AUTHORIZED: Report $report_id is restricted for project $project_id", 403);

        if (isset($_GET['pid']) && $_GET['pid'] == $project_id) {

            // this $user_rights block , is required for DAGS (DATA ACCESS GROUPS)
            global $user_rights;
            $user_rights_project = \REDCap::getUserRights($user);
            $user_rights = $user_rights_project[$user];
            // $this->emDebug("user rights here", $user_rights);

            // We are in project context so we can actually pull the report
            // This is actually a recursive call to this same php page from the server
            if ($this->raw_data) {
                $report = REDCap::getReport($this->report_id, 'json', false);
            } else {
                $report = REDCap::getReport($this->report_id, 'json', true);
            }
        } else {
            // Because exporting a report must be done in project context, we are using a callback to another page to accomplish this
            $url = $this->getUrl('service.php', true, true) . "&pid=$project_id";

            $body = array(
                'token' => $this->token,
                'request' => 'reports',
                'user' => $user,
                'project_id' => (string)intval($project_id),
                'report_id' => (string)intval($report_id),
                'raw_data' => $this->raw_data ? 1 : 0
            );

            $callback_fields = $this->createInternalCallbackFields($project_id, $report_id);
            if ($callback_fields !== null) {
                $body = array_merge($body, $callback_fields);
            }

            $log_body = $body;
            $log_body['token'] = '[REDACTED]';
            if (isset($log_body['internal_callback_sig'])) {
                $log_body['internal_callback_sig'] = '[REDACTED]';
            }
            if (isset($log_body['internal_callback_nonce'])) {
                $log_body['internal_callback_nonce'] = '[REDACTED]';
            }
            $this->emDebug("Resending to myself: " . json_encode($log_body));
            $report = http_post($url, $body, $timeout=10, 'application/json', "", null);
            if ($report === false) $this->returnError("COULD NOT RETRIEVE REPORT: User $user trying to get report $report_id for project $project_id");
        }
        //$this->emDebug("Got Report",$report);
        $report = json_decode($report,true);
        return $report;
    }


    /**
     * Retrieves report metadata on each field for the specified report_id. The metadata returned are: form_name, field_name, field_order,
     * field_label, field_type, field_options, field_validation.
     *
     * An array of metadata is returned.
     *
     * @param $project_id
     * @param $user
     * @param $report_id
     * @return array
     */
    function getReportColumns($project_id, $user, $report_id) {

        // Verify permissions
        if (! $this->verifyExportRights($project_id, $user) ) $this->returnError("NOT AUTHORIZED: User $user trying to get report columns for report $report_id for project $project_id");

        // Check to make sure this report belongs to this project
        if (! $this->checkReportInProject($project_id, $report_id) ) $this->returnError("NOT AUTHORIZED: Report $report_id is not part of project $project_id");

        // Enforce project-level allowed_reports restriction when enabled
        if (! $this->isReportAllowed($project_id, $report_id) ) $this->returnError("NOT AUTHORIZED: Report $report_id is restricted for project $project_id", 403);


        // GET COLUMNS FROM REPORT
        $sql = "
            select
               rm.form_name,
               rrf.field_name,
               rrf.field_order,
               rm.element_label as field_label,
               rm.element_type as field_type,
               rm.element_enum as field_options,
               rm.element_validation_type as field_validation
            from
                 redcap_reports_fields rrf
            join redcap_reports rr on rr.report_id = rrf.report_id
            join redcap_metadata rm on rm.field_name = rrf.field_name and rm.project_id = rr.project_id
            where rrf.report_id = " . intval($report_id) . "
            and rrf.limiter_group_operator is null
            order by rrf.field_order";
        $q = db_query($sql);

        $columns = array();
        while ($row = db_fetch_assoc($q)) $columns[] = $row;

        if (empty($columns) || $columns == false) $this->returnError("COULD NOT RETRIEVE REPORT COLUMNS: User $user trying to get report columns for report $report_id for project $project_id");

        $result = array(
            'report_id' => $report_id,
            'project_id' => $project_id,
            'user' => $user,
            'columns' => $columns
        );

        return $result;
    }


    /**
     * Check whether the project allows BioCatalyst access to the specified report_id.
     * Fails closed when are_reports_restricted is 'yes' and allowed_reports does not contain the ID.
     *
     * @param int $project_id
     * @param int $report_id
     * @return bool
     */
    function isReportAllowed($project_id, $report_id)
    {
        $are_restricted = $this->getProjectSetting('are_reports_restricted', $project_id);
        if ($are_restricted !== 'yes') {
            return true;
        }

        $allowed_reports = $this->getProjectSetting('allowed_reports', $project_id);
        if (!is_array($allowed_reports) || empty($allowed_reports)) {
            return false;
        }

        $report_id_str = (string)intval($report_id);
        foreach ($allowed_reports as $allowed) {
            if ((is_string($allowed) || is_int($allowed)) && trim((string)$allowed) === $report_id_str) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check to ensure this report belongs to the specified project before retrieving report
     *
     * @param $project_id - project that the report is associated
     * @param $report_id - specific report of interest
     * @return bool true | false
     */
    function checkReportInProject($project_id, $report_id)
    {
        // Make sure this report_id belongs to this project_id otherwise we don't get
        // a nice message returned
        $sql = "select count(1) from redcap_reports
                  where project_id = " . intval($project_id) . "
                  and report_id = " . intval($report_id);

        $q = $this->query($sql);
        $num_reports = db_fetch_assoc($q);
        if ($num_reports["count(1)"] == 1) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Retrieve an array of project ids that have the Access Reports checkbox selected in the project configuration.
     * Return array of projects and project titles where BioCatalyst is enabled.
     *
     * @return array
     */
    function getEnabledProjects() {
        $projects = array();
        $sql = "select rp.project_id, rp.app_title
          from redcap_external_modules rem
          left join redcap_external_module_settings rems on rem.external_module_id = rems.external_module_id
          left join redcap_projects rp on rems.project_id = rp.project_id
          where rem.directory_prefix = 'biocatalyst_link'
          and rems.key = 'biocatalyst-enabled'
          and rems.value = 'true'";
        $q = $this->query($sql);
        while($row = db_fetch_assoc($q)) $projects[] = $row;

        return $projects;
    }


    /**
     * Utility function to verify IP is from valid range if specified
     *
     * e.g. 192.168.123.1 = 192.168.123.1/30
     * @param $CIDR
     * @return bool true | false
     */
    public static function ipCIDRCheck ($CIDR, $ip) {
        if (!is_string($CIDR) || !is_string($ip)) {
            return false;
        }

        $CIDR = trim($CIDR);
        $ip = trim($ip);
        if ($CIDR === '' || $ip === '') {
            return false;
        }

        $ip_bin = @inet_pton($ip);
        if ($ip_bin === false) {
            return false;
        }

        $parts = explode('/', $CIDR);
        if (count($parts) > 2) {
            return false;
        }

        $net = trim($parts[0]);
        $net_bin = @inet_pton($net);
        if ($net_bin === false) {
            return false;
        }

        // Require matching address families (IPv4 vs IPv6)
        if (strlen($ip_bin) !== strlen($net_bin)) {
            return false;
        }

        $max_bits = strlen($net_bin) * 8;
        if (count($parts) === 2) {
            $mask_str = trim($parts[1]);
            if ($mask_str === '' || !ctype_digit($mask_str)) {
                return false;
            }
            $mask = (int)$mask_str;
            if ($mask < 0 || $mask > $max_bits) {
                return false;
            }
        } else {
            $mask = $max_bits;
        }

        $full_bytes = intdiv($mask, 8);
        $remaining_bits = $mask % 8;

        if ($full_bytes > 0 && substr($ip_bin, 0, $full_bytes) !== substr($net_bin, 0, $full_bytes)) {
            return false;
        }

        if ($remaining_bits > 0) {
            $byte_mask = (0xFF << (8 - $remaining_bits)) & 0xFF;
            if ((ord($ip_bin[$full_bytes]) & $byte_mask) !== (ord($net_bin[$full_bytes]) & $byte_mask)) {
                return false;
            }
        }

        return true;
    }

}