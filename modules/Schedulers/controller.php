<?php
/**
 * This file is part of SinergiaCRM.
 * SinergiaCRM is a work developed by SinergiaTIC Association, based on SuiteCRM.
 * Copyright (C) 2013 - 2026 SinergiaTIC Association
 *
 * This program is free software; you can redistribute it and/or modify it under
 * the terms of the GNU Affero General Public License version 3 as published by the
 * Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS
 * FOR A PARTICULAR PURPOSE. See the GNU Affero General Public License for more
 * details.
 *
 * You should have received a copy of the GNU Affero General Public License along with
 * this program; if not, see http://www.gnu.org/licenses or write to the Free
 * Software Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA
 * 02110-1301 USA.
 *
 * You can contact SinergiaTIC Association at email address info@sinergiacrm.org.
 */

if (!defined('sugarEntry') || !sugarEntry) {
    die('Not A Valid Entry Point');
}

require_once 'modules/SchedulersJobs/SchedulersJob.php';

class SchedulersController extends SugarController
{
    /**
     * Runs a scheduled task on demand, synchronously, and records the result
     * in the scheduler job log, exactly as the job queue does for cron executions.
     *
     * @return void
     */
    public function action_runnow()
    {
        global $current_user;

        // Only administrators may run scheduled tasks on demand
        if (empty($current_user) || empty($current_user->is_admin)) {
            SugarApplication::appendErrorMessage(translate('LBL_RUN_NOW_DENIED', 'Schedulers'));
            SugarApplication::redirect('index.php?module=Schedulers&action=index');
            return;
        }

        $record = isset($_REQUEST['record']) ? $_REQUEST['record'] : '';
        $scheduler = BeanFactory::getBean('Schedulers', $record);
        if (!$scheduler || empty($scheduler->id) || $scheduler->deleted) {
            SugarApplication::appendErrorMessage(translate('LBL_RUN_NOW_NOT_FOUND', 'Schedulers'));
            SugarApplication::redirect('index.php?module=Schedulers&action=index');
            return;
        }

        // Only active schedulers can be run manually
        if ($scheduler->status !== 'Active') {
            SugarApplication::appendErrorMessage(translate('LBL_RUN_ONLY_ACTIVE', 'Schedulers'));
            SugarApplication::redirect('index.php?module=Schedulers&action=DetailView&record=' . $scheduler->id);
            return;
        }

        // Validate function targets before running.
        // A scheduler pointing to a non-existent function would cause a fatal
        // error (call_user_func_array on an undefined function) in the web
        // process, so it is rejected here with a friendly message.
        // The job functions file is loaded first, exactly as SchedulersJob::runJob
        // does, so that functions defined there (and in its stic custom extensions)
        // are available for the check
        require_once 'modules/Schedulers/_AddJobsHere.php';
        if (strpos($scheduler->job, 'function::') === 0 && !is_callable(substr($scheduler->job, 10))) {
            SugarApplication::appendErrorMessage(sprintf(translate('LBL_RUN_NOW_INVALID_TARGET', 'Schedulers'), $scheduler->name));
            SugarApplication::redirect('index.php?module=Schedulers&action=DetailView&record=' . $scheduler->id);
            return;
        }

        // Create the job exactly as the job queue does (Scheduler::createJob),
        // so the execution is visible in the scheduler job log with its resolution
        $job = $scheduler->createJob();
        $job->status = SchedulersJob::JOB_STATUS_RUNNING;
        $job->client = 'manual-' . $current_user->id;
        $job->save(false);

        // Close the session so that a long-running task does not lock the
        // requesting user session; it is reopened to set the result message
        session_write_close();

        // Some tasks may take a long time to complete
        set_time_limit(0);

        // If the job code causes a fatal error, the web
        // request would end with an ugly 500 page. This shutdown handler resolves
        // the job as failed and redirects the user with a friendly message
        $jobId = $job->id;
        $redirectUrl = 'index.php?module=Schedulers&action=DetailView&record=' . $scheduler->id;
        register_shutdown_function(function () use ($jobId, $redirectUrl) {
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
                return;
            }
            // Ensure the job does not remain stuck as "running"
            $failedJob = BeanFactory::getBean('SchedulersJobs', $jobId);
            if ($failedJob && $failedJob->status == SchedulersJob::JOB_STATUS_RUNNING) {
                $failedJob->resolveJob(SchedulersJob::JOB_FAILURE, translate('ERR_FAILED', 'SchedulersJobs'));
            }
            @session_start();
            SugarApplication::appendErrorMessage(translate('LBL_RUN_NOW_ABORTED', 'Schedulers'));
            SugarApplication::redirect($redirectUrl);
        });

        $result = SchedulersJob::runJobId($job->id, $job->client);

        // Reopen the session to be able to set the flash message
        @session_start();

        $redirectUrl = 'index.php?module=Schedulers&action=DetailView&record=' . $scheduler->id;
        if ($result) {
            SugarApplication::appendSuccessMessage(sprintf(translate('LBL_RUN_NOW_SUCCESS', 'Schedulers'), $scheduler->name));
        } else {
            SugarApplication::appendErrorMessage(sprintf(translate('LBL_RUN_NOW_FAILURE', 'Schedulers'), $scheduler->name));
        }

        // Job resolution and messages are available in the scheduler job log
        SugarApplication::redirect($redirectUrl);
    }
}
