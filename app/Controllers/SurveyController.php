<?php

namespace App\Controllers;

use App\Models\AlumniModel;
use App\Models\AnswerModel;
use App\Models\CategoryModel;
use App\Models\ChoiceModel;
use App\Models\QuestionModel;
use App\Models\ResponseModel;
use App\Models\SurveyModel;
use App\Models\UserAccountModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Files\File;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Database;

class SurveyController extends BaseController
{
    private SurveyModel $surveyModel;
    private CategoryModel $categoryModel;
    private QuestionModel $questionModel;
    private ChoiceModel $choiceModel;
    private ResponseModel $responseModel;
    private AnswerModel $answerModel;
    private AlumniModel $alumniModel;
    private UserAccountModel $userAccountModel;
    private BaseConnection $db;

    public function __construct()
    {
        $this->surveyModel = new SurveyModel();
        $this->categoryModel = new CategoryModel();
        $this->questionModel = new QuestionModel();
        $this->choiceModel = new ChoiceModel();
        $this->responseModel = new ResponseModel();
        $this->answerModel = new AnswerModel();
        $this->alumniModel = new AlumniModel();
        $this->userAccountModel = new UserAccountModel();
        $this->db = Database::connect();
    }

    public function list(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $surveys = $this->getStructuredSurveys();
        $total = count($surveys);
        $rawPage = $this->request->getGet('page');
        $rawPerPage = $this->request->getGet('per_page');
        if ($rawPage !== null || $rawPerPage !== null) {
            $perPage = max(1, min(100, (int) ($rawPerPage ?: 20)));
            $page = max(1, (int) ($rawPage ?: 1));
            $offset = ($page - 1) * $perPage;
            return $this->response->setJSON([
                'success'    => true,
                'data'       => array_slice($surveys, $offset, $perPage),
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'total_pages' => max(1, (int) ceil($total / $perPage)),
                ],
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'data'    => $surveys,
            'total'   => $total,
        ]);
    }

    public function create(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $raw = $this->getRequestData();
        $title = trim((string) ($raw['title'] ?? ''));
        $description = trim((string) ($raw['description'] ?? ''));
        $categories = $this->normalizeCategoriesInput($raw['categories'] ?? []);
        $openDatetime = $this->normalizeSurveyDatetime($raw['open_datetime'] ?? null);
        $closeDatetime = $this->normalizeSurveyDatetime($raw['close_datetime'] ?? null);
        $scheduledFor = $this->normalizeSurveyDatetime($raw['scheduled_for'] ?? null);
        if ($scheduledFor !== null && strtotime($scheduledFor) <= time()) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Scheduled time must be in the future.',
                'errors' => ['Scheduled time must be in the future'],
            ]);
        }

        $validationErrors = $this->validateSurveyWizardPayload($title, $description, $openDatetime, $closeDatetime, $categories);
        if ($validationErrors !== []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $validationErrors[0],
                'errors' => $validationErrors,
            ]);
        }

        $this->ensureSurveyCampusColumn();
        $campusCtx = $this->resolveAuthenticatedCampusContext();
        $creatorCampusId = (int) ($campusCtx['campusId'] ?? 0);
        if ($campusCtx['scoped'] && $creatorCampusId <= 0) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Your account does not have a valid campus assignment.',
            ]);
        }

        $this->db->transStart();

        $surveyInsert = [
            'title' => $title,
            'description' => $description,
            'campus_id' => $creatorCampusId > 0 ? $creatorCampusId : null,
            'status' => 'open',
            'allow_multiple_responses' => false,
            'current_batch' => 1,
            'open_datetime' => $openDatetime,
            'close_datetime' => $closeDatetime,
            'survey_state' => 'not posted',
        ];
        if ($scheduledFor !== null) {
            $surveyInsert['scheduled_for'] = $scheduledFor;
        }
        $this->surveyModel->insert($surveyInsert);
        $surveyId = (int) $this->surveyModel->getInsertID();

        $this->syncSurveyStructure($surveyId, $categories);

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Created Survey',
                'surveys',
                "Failed to create survey \"{$title}\" due to a database error.",
                [
                    'campus_id'     => $creatorCampusId > 0 ? $creatorCampusId : null,
                    'survey_title'  => $title,
                    'error_message' => 'Database transaction failed while creating survey.',
                    'status'        => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to create survey right now.',
            ]);
        }

        $created = $this->surveyModel->find($surveyId);
        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        \App\Models\Activity_Model::record(
            'Created Survey',
            'surveys',
            "{$actorName} created survey \"{$title}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => $creatorCampusId > 0 ? $creatorCampusId : null,
                'survey_title'       => $title,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setStatusCode(201)->setJSON([
            'success' => true,
            'message' => 'Survey created successfully.',
            'data' => $this->formatSurvey(
                is_array($created) ? $created : [
                    'id' => $surveyId,
                    'title' => $title,
                    'description' => $description,
                    'created_at' => date('Y-m-d H:i:s'),
                    'status' => 'open',
                    'allow_multiple_responses' => false,
                    'current_batch' => 1,
                    'open_datetime' => $openDatetime,
                    'close_datetime' => $closeDatetime,
                    'survey_state' => 'not posted',
                ],
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function delete(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $this->db->transStart();
        $this->deleteSurveyStructure($surveyId);
        $this->responseModel->where('survey_id', $surveyId)->delete();
        $this->surveyModel->delete($surveyId);
        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Deleted Survey',
                'surveys',
                "Failed to delete survey #{$surveyId} due to a database error.",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                    'error_message'      => 'Database transaction failed while deleting survey.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete survey right now.',
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Deleted Survey',
            'surveys',
            "{$actorName} deleted survey \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'before'             => [
                    'title'         => $surveyTitle,
                    'status'        => (string) ($survey['status'] ?? ''),
                    'survey_state'  => (string) ($survey['survey_state'] ?? ''),
                    'current_batch' => (int) ($survey['current_batch'] ?? 1),
                ],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Survey deleted successfully.',
        ]);
    }

    public function update(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $title = trim((string) ($raw['title'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($survey['title'] ?? ''));
        }
        $description = trim((string) ($raw['description'] ?? (string) ($survey['description'] ?? '')));
        $openDatetime = array_key_exists('open_datetime', $raw) && $raw['open_datetime'] !== null && trim((string) $raw['open_datetime']) !== ''
            ? $this->normalizeSurveyDatetime($raw['open_datetime'])
            : $this->normalizeSurveyDatetime($survey['open_datetime'] ?? null);
        $closeDatetime = array_key_exists('close_datetime', $raw) && $raw['close_datetime'] !== null && trim((string) $raw['close_datetime']) !== ''
            ? $this->normalizeSurveyDatetime($raw['close_datetime'])
            : $this->normalizeSurveyDatetime($survey['close_datetime'] ?? null);
        $categoriesProvided = array_key_exists('categories', $raw);
        $categories = $categoriesProvided
            ? $this->normalizeCategoriesInput($raw['categories'])
            : $this->getCategoriesForSurvey($surveyId);

        if ($title === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Survey title is required.',
                'errors' => ['Survey name is required'],
            ]);
        }

        $scheduledFor = array_key_exists('scheduled_for', $raw)
            ? $this->normalizeSurveyDatetime($raw['scheduled_for'])
            : null;
        if ($scheduledFor !== null && strtotime($scheduledFor) <= time()) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Scheduled time must be in the future.',
                'errors' => ['Scheduled time must be in the future'],
            ]);
        }

        if ($categoriesProvided) {
            $validationErrors = $this->validateSurveyWizardPayload($title, $description, $openDatetime, $closeDatetime, $categories, true);
            if ($validationErrors !== []) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => $validationErrors[0],
                    'errors' => $validationErrors,
                ]);
            }
        } else {
            if ($openDatetime !== null && $closeDatetime !== null && strtotime($closeDatetime) < strtotime($openDatetime)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Close date and time must be later than the open date and time.',
                    'errors' => ['Closing date must be after opening date'],
                ]);
            }
        }

        $this->db->transStart();

        $surveyUpdate = [
            'title' => $title,
            'description' => $description,
            'open_datetime' => $openDatetime,
            'close_datetime' => $closeDatetime,
        ];
        if (array_key_exists('scheduled_for', $raw)) {
            $surveyUpdate['scheduled_for'] = $scheduledFor;
        }
        $this->surveyModel->update($surveyId, $surveyUpdate);

        if ($categoriesProvided) {
            $this->syncSurveyStructure($surveyId, $categories);
        }

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Updated Survey',
                'surveys',
                "Failed to update survey \"{$title}\" due to a database error.",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                    'error_message'      => 'Database transaction failed while updating survey.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to update survey right now.',
            ]);
        }

        $updated = $this->surveyModel->find($surveyId);
        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyDiff = \App\Models\Activity_Model::buildDiff(
            $survey,
            $surveyUpdate,
            ['title', 'description', 'open_datetime', 'close_datetime', 'scheduled_for']
        );
        \App\Models\Activity_Model::record(
            'Updated Survey',
            'surveys',
            "{$actorName} updated survey \"{$title}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $title,
                'categories_updated' => $categoriesProvided,
                'before'             => $surveyDiff['before'],
                'after'              => $surveyDiff['after'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Survey updated successfully.',
            'data' => $this->formatSurvey(
                is_array($updated) ? $updated : $survey,
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function nextBatch(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $batch = max(1, (int) ($survey['current_batch'] ?? 1));

        $updateData = ['current_batch' => $batch + 1];
        if (\Config\Database::connect()->fieldExists('inactivity_processed_at', 'surveys')) {
            $updateData['inactivity_processed_at'] = null;
        }
        $this->surveyModel->update($surveyId, $updateData);

        $updated = $this->surveyModel->find($surveyId);
        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Opened New Survey Cycle',
            'surveys',
            "{$actorName} opened Batch " . ($batch + 1) . " for survey \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'before'             => ['current_batch' => $batch],
                'after'              => ['current_batch' => $batch + 1],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'New survey cycle opened. Alumni can submit for this batch.',
            'data' => $this->formatSurvey(
                is_array($updated) ? $updated : $survey,
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function updateAllowMultiple(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $allowed = null;
        if (array_key_exists('allowed', $raw)) {
            $allowed = filter_var($raw['allowed'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        } elseif (array_key_exists('allow_multiple_responses', $raw)) {
            $allowed = filter_var($raw['allow_multiple_responses'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        if ($allowed === null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Send "allowed": true/false (or allow_multiple_responses).',
            ]);
        }

        $previousAllowed = filter_var($survey['allow_multiple_responses'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->surveyModel->update($surveyId, [
            'allow_multiple_responses' => (bool) $allowed,
        ]);

        $updated = $this->surveyModel->find($surveyId);
        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Updated Survey Multiple-Response Setting',
            'surveys',
            "{$actorName} " . ($allowed ? 'enabled' : 'disabled') . " multiple responses for \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'before'             => ['allow_multiple_responses' => $previousAllowed],
                'after'              => ['allow_multiple_responses' => (bool) $allowed],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => $allowed
                ? 'Multiple responses enabled: alumni can submit more than once while the survey is accepting responses.'
                : 'Multiple responses disabled: each alumni can submit only once.',
            'data' => $this->formatSurvey(
                is_array($updated) ? $updated : $survey,
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function updateStatus(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $status = strtolower(trim((string) ($raw['status'] ?? '')));
        if (! in_array($status, ['open', 'closed'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Status must be "open" or "closed".',
            ]);
        }

        $oldStatus = (string) ($survey['status'] ?? 'open');
        $statusUpdate = ['status' => $status];
        if ($status === 'open' && $oldStatus === 'closed' && \Config\Database::connect()->fieldExists('inactivity_processed_at', 'surveys')) {
            $statusUpdate['inactivity_processed_at'] = null;
        }
        $this->surveyModel->update($surveyId, $statusUpdate);
        $updated = $this->surveyModel->find($surveyId);

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Updated Survey Status',
            'surveys',
            "{$actorName} changed the status of \"{$surveyTitle}\" from {$oldStatus} to {$status}.",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'before'             => ['status' => $oldStatus],
                'after'              => ['status' => $status],
                'old_status'         => $oldStatus,
                'new_status'         => $status,
                'status'             => 'success',
            ],
            $this->request
        );

        $inactivityResult = null;
        if ($status === 'closed' && $oldStatus !== 'closed') {
            $inactivityResult = (new \App\Services\AlumniInactivityService())->processClosedSurvey($surveyId);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => $status === 'closed' ? 'Survey closed to alumni responses.' : 'Survey reopened.',
            'inactivity_tracking' => $inactivityResult,
            'data' => $this->formatSurvey(
                is_array($updated) ? $updated : $survey,
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function updateState(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $state = strtolower(trim((string) ($raw['survey_state'] ?? $raw['state'] ?? '')));
        if (! in_array($state, ['posted', 'not posted'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Survey state must be "posted" or "not posted".',
                'errors' => ['Survey state must be "posted" or "not posted".'],
            ]);
        }

        $publishMethod = strtolower(trim((string) ($raw['publish_method'] ?? '')));
        $scheduledFor = $this->normalizeSurveyDatetime($raw['scheduled_for'] ?? null);
        if ($publishMethod === 'scheduled') {
            if ($scheduledFor === null) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Please select a publish date and time.',
                    'errors' => ['Please select a publish date and time.'],
                ]);
            }
            if (strtotime($scheduledFor) <= time()) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Scheduled time must be in the future.',
                    'errors' => ['Scheduled time must be in the future'],
                ]);
            }
        }

        $openDatetime = $this->normalizeSurveyDatetime($survey['open_datetime'] ?? null);
        $closeDatetime = $this->normalizeSurveyDatetime($survey['close_datetime'] ?? null);
        if ($state === 'posted' && ($openDatetime === null || $closeDatetime === null)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Set both open time and close time before posting this survey.',
                'errors' => ['Set both open time and close time before posting this survey.'],
            ]);
        }

        $categories = $this->getCategoriesForSurvey($surveyId);
        $totalQuestions = 0;
        foreach ($categories as $category) {
            $totalQuestions += count($category['questions'] ?? []);
        }
        if ($state === 'posted' && $totalQuestions < 1) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'At least one question is required',
                'errors' => ['At least one question is required'],
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        $previousState = (string) ($survey['survey_state'] ?? 'not posted');
        if ($publishMethod === 'scheduled' && $scheduledFor !== null) {
            $this->surveyModel->update($surveyId, [
                'survey_state' => 'not posted',
                'scheduled_for' => $scheduledFor,
            ]);
            $updated = $this->surveyModel->find($surveyId);

            \App\Models\Activity_Model::record(
                'Scheduled Survey Publication',
                'surveys',
                "{$actorName} scheduled survey \"{$surveyTitle}\" for publication on {$scheduledFor}.",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                    'survey_title'       => $surveyTitle,
                    'before'             => ['survey_state' => $previousState, 'scheduled_for' => $survey['scheduled_for'] ?? null],
                    'after'              => ['survey_state' => 'not posted', 'scheduled_for' => $scheduledFor],
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Survey scheduled for publication.',
                'data' => $this->formatSurvey(
                    is_array($updated) ? $updated : $survey,
                    $this->getCategoriesForSurvey($surveyId)
                ),
            ]);
        }

        $this->surveyModel->update($surveyId, [
            'survey_state' => $state,
            'scheduled_for' => null,
        ]);
        $updated = $this->surveyModel->find($surveyId);

        \App\Models\Activity_Model::record(
            $state === 'posted' ? 'Published Survey' : 'Unpublished Survey',
            'surveys',
            "{$actorName} marked survey \"{$surveyTitle}\" as {$state}.",
            [
                'affected_record_id' => (string) $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'before'             => ['survey_state' => $previousState],
                'after'              => ['survey_state' => $state],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => $state === 'posted'
                ? 'Survey posted successfully.'
                : 'Survey marked as not posted.',
            'data' => $this->formatSurvey(
                is_array($updated) ? $updated : $survey,
                $this->getCategoriesForSurvey($surveyId)
            ),
        ]);
    }

    public function addQuestion(int $surveyId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $text = trim((string) ($raw['text'] ?? ''));
        $type = trim((string) ($raw['type'] ?? ''));
        $options = $this->normalizeQuestionOptions($raw['options'] ?? []);
        $categoryId = $this->resolveCategoryForSurvey(
            $surveyId,
            isset($raw['category_id']) ? (int) $raw['category_id'] : null,
            trim((string) ($raw['category_name'] ?? ''))
        );

        if ($text === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Question text is required.',
            ]);
        }

        if (! in_array($type, ['text', 'multiple_choice', 'checkbox', 'rating', 'image'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Invalid question type.',
            ]);
        }

        if (in_array($type, ['multiple_choice', 'checkbox'], true) && count($options) < 2) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Choice-based questions need at least 2 options.',
            ]);
        }

        $this->db->transStart();

        $resolvedAnalyticsKey = isset($raw['analytics_key']) && trim((string) $raw['analytics_key']) !== ''
            ? substr(trim((string) $raw['analytics_key']), 0, 64)
            : (isset($raw['analyticsKey']) && trim((string) $raw['analyticsKey']) !== ''
                ? substr(trim((string) $raw['analyticsKey']), 0, 64)
                : \App\Services\AnalyticsService::inferPreMadeAnalyticsKey($text));

        $this->questionModel->insert([
            'category_id' => $categoryId,
            'question_text' => $text,
            'question_type' => $type,
            'required' => filter_var($raw['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'analytics_key' => $resolvedAnalyticsKey,
        ]);
        $questionId = (int) $this->questionModel->getInsertID();

        foreach (in_array($type, ['multiple_choice', 'checkbox'], true) ? $options : [] as $option) {
            $this->choiceModel->insert([
                'question_id' => $questionId,
                'choice_text' => $option,
            ]);
        }

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Added Survey Question',
                'surveys',
                "Failed to add question to survey #{$surveyId}.",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                    'error_message'      => 'Database transaction failed while adding survey question.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to save question right now.',
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Added Survey Question',
            'surveys',
            "{$actorName} added a {$type} question to \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $questionId,
                'survey_id'          => $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'question_type'      => $type,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Question added successfully.',
            'data' => $this->getQuestionById($questionId),
        ]);
    }

    public function updateQuestion(int $questionId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $question = $this->questionModel->find($questionId);
        if (! is_array($question)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question not found.',
            ]);
        }

        $qCat = $this->categoryModel->find((int) ($question['category_id'] ?? 0));
        if (! is_array($qCat) || ! is_array($this->findScopedSurvey((int) ($qCat['survey_id'] ?? 0)))) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question not found.',
            ]);
        }

        $category = $this->categoryModel->find((int) $question['category_id']);
        if (! is_array($category)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question category not found.',
            ]);
        }

        if (! is_array($this->findScopedSurvey((int) ($category['survey_id'] ?? 0)))) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $text = trim((string) ($raw['text'] ?? ''));
        $type = trim((string) ($raw['type'] ?? (string) ($question['question_type'] ?? '')));
        $options = $this->normalizeQuestionOptions($raw['options'] ?? []);
        $categoryId = $this->resolveCategoryForSurvey(
            (int) $category['survey_id'],
            isset($raw['category_id']) ? (int) $raw['category_id'] : (int) $question['category_id'],
            trim((string) ($raw['category_name'] ?? ''))
        );

        if ($text === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Question text is required.',
            ]);
        }

        if (! in_array($type, ['text', 'multiple_choice', 'checkbox', 'rating', 'image'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Invalid question type.',
            ]);
        }

        if (in_array($type, ['multiple_choice', 'checkbox'], true) && count($options) < 2) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Choice-based questions need at least 2 options.',
            ]);
        }

        $this->db->transStart();

        $questionUpdate = [
            'category_id' => $categoryId,
            'question_text' => $text,
            'question_type' => $type,
            'required' => array_key_exists('required', $raw)
                ? filter_var($raw['required'], FILTER_VALIDATE_BOOLEAN)
                : filter_var($question['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        if (array_key_exists('analytics_key', $raw)) {
            $cleanAnalyticsKey = trim((string) ($raw['analytics_key'] ?? ''));
            $questionUpdate['analytics_key'] = $cleanAnalyticsKey !== '' ? $cleanAnalyticsKey : null;
        }
        $this->questionModel->update($questionId, $questionUpdate);

        $this->choiceModel->where('question_id', $questionId)->delete();
        foreach (in_array($type, ['multiple_choice', 'checkbox'], true) ? $options : [] as $option) {
            $this->choiceModel->insert([
                'question_id' => $questionId,
                'choice_text' => $option,
            ]);
        }

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Updated Survey Question',
                'surveys',
                "Failed to update survey question #{$questionId}.",
                [
                    'affected_record_id' => (string) $questionId,
                    'survey_id'          => (int) ($category['survey_id'] ?? 0),
                    'error_message'      => 'Database transaction failed while updating survey question.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to update question right now.',
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $qDiff = \App\Models\Activity_Model::buildDiff(
            $question,
            $questionUpdate,
            ['question_text', 'question_type', 'required']
        );
        \App\Models\Activity_Model::record(
            'Updated Survey Question',
            'surveys',
            "{$actorName} updated survey question #{$questionId}.",
            [
                'affected_record_id' => (string) $questionId,
                'survey_id'          => (int) ($category['survey_id'] ?? 0),
                'before'             => $qDiff['before'],
                'after'              => $qDiff['after'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Question updated successfully.',
            'data' => $this->getQuestionById($questionId),
        ]);
    }

    public function deleteQuestion(int $questionId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden.',
            ]);
        }

        $question = $this->questionModel->find($questionId);
        if (! is_array($question)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question not found.',
            ]);
        }

        $qCat = $this->categoryModel->find((int) ($question['category_id'] ?? 0));
        if (! is_array($qCat) || ! is_array($this->findScopedSurvey((int) ($qCat['survey_id'] ?? 0)))) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Question not found.',
            ]);
        }

        if (\App\Services\AnalyticsService::isProtectedPreMadeQuestion(
            (string) ($question['question_text'] ?? ''),
            (string) ($question['analytics_key'] ?? '')
        )) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Pre-made employment questions cannot be deleted.',
            ]);
        }

        $this->deleteSurveyAnswerImagesForQuestionIds([$questionId]);
        $this->db->transStart();
        $this->db->table('question_logic')->where('question_id', $questionId)->delete();
        $this->db->table('answers')->where('question_id', $questionId)->delete();
        $this->choiceModel->where('question_id', $questionId)->delete();
        $this->questionModel->delete($questionId);
        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Deleted Survey Question',
                'surveys',
                "Failed to delete survey question #{$questionId}.",
                [
                    'affected_record_id' => (string) $questionId,
                    'survey_id'          => (int) ($qCat['survey_id'] ?? 0),
                    'error_message'      => 'Database transaction failed while deleting survey question.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete question right now.',
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        \App\Models\Activity_Model::record(
            'Deleted Survey Question',
            'surveys',
            "{$actorName} removed survey question #{$questionId}.",
            [
                'affected_record_id' => (string) $questionId,
                'survey_id'          => (int) ($qCat['survey_id'] ?? 0),
                'before'             => [
                    'question_text' => (string) ($question['question_text'] ?? ''),
                    'question_type' => (string) ($question['question_type'] ?? ''),
                ],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Question removed successfully.',
        ]);
    }

    public function submitResponse(int $surveyId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $rawUserEmail = trim((string) ($raw['user_email'] ?? ''));

        $isStaffProxy = $this->isStaffAuthorized()
            && $rawUserEmail !== ''
            && filter_var($rawUserEmail, FILTER_VALIDATE_EMAIL);

        if (! $isStaffProxy && ! $this->isSurveyOpenForResponses($survey)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'This survey is closed and no longer accepts alumni responses.',
            ]);
        }

        if (! $isStaffProxy) {
            $rawConsent = $raw['privacy_consent'] ?? $this->request->getPost('privacy_consent');
            $consentAccepted = is_bool($rawConsent)
                ? $rawConsent
                : in_array(strtolower(trim((string) $rawConsent)), ['1', 'true', 'yes', 'on'], true);
            if (! $consentAccepted) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Please confirm the RA 10173 Data Privacy Notice & Informed Consent before submitting your survey.',
                ]);
            }
        }

        $questions = $this->getQuestionRecordsForSurvey($surveyId);
        if ($questions === []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'This survey does not have any questions yet.',
            ]);
        }

        $answersPayload = $raw['answers'] ?? [];
        if (is_string($answersPayload)) {
            $decodedAnswers = json_decode($answersPayload, true);
            $answersPayload = is_array($decodedAnswers) ? $decodedAnswers : [];
        }
        if (! is_array($answersPayload)) {
            $answersPayload = [];
        }
        $answersByQuestion = [];
        foreach ($answersPayload as $item) {
            if (! is_array($item)) {
                continue;
            }

            $questionId = isset($item['question_id']) ? (int) $item['question_id'] : 0;
            if ($questionId > 0) {
                $answersByQuestion[$questionId] = $item;
            }
        }

        $questionMap = [];
        foreach ($questions as $question) {
            $questionMap[(int) $question['id']] = $question;
        }

        // Batch-load all valid choices for this survey in one query (eliminates N+1 choice lookups)
        $validChoiceMapByQuestion = [];
        $questionIdsForChoices = array_keys($questionMap);
        if ($questionIdsForChoices !== []) {
            $allChoiceRows = $this->choiceModel
                ->whereIn('question_id', $questionIdsForChoices)
                ->findAll();
            foreach ($allChoiceRows as $cr) {
                $qIdKey = (int) ($cr['question_id'] ?? 0);
                $cIdKey = (int) ($cr['id'] ?? 0);
                if ($qIdKey > 0 && $cIdKey > 0) {
                    $validChoiceMapByQuestion[$qIdKey][$cIdKey] = $cr;
                }
            }
        }

        $normalizedAnswers = [];
        $hasAnyAnswered = false;

        foreach ($questionMap as $questionId => $question) {
            $answer = $answersByQuestion[$questionId] ?? null;
            $questionType = (string) $question['question_type'];

            if (! is_array($answer)) {
                $normalizedAnswers[] = [
                    'question_id' => $questionId,
                    'question_type' => $questionType,
                    'choice_id' => null,
                    'answer_text' => null,
                    'answer_image' => null,
                ];
                continue;
            }

            if ($questionType === 'checkbox') {
                $rawIds = [];
                if (isset($answer['choice_ids']) && is_array($answer['choice_ids'])) {
                    $rawIds = $answer['choice_ids'];
                } elseif (isset($answer['choice_id']) && is_numeric($answer['choice_id'])) {
                    $rawIds = [$answer['choice_id']];
                }
                $selectedIds = array_values(array_unique(array_filter(
                    array_map(static fn ($v): int => (int) $v, $rawIds),
                    static fn (int $v): bool => $v > 0
                )));

                if ($selectedIds === []) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => null,
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                    continue;
                }

                $validChoices = [];
                foreach ($selectedIds as $sid) {
                    if (isset($validChoiceMapByQuestion[$questionId][$sid])) {
                        $validChoices[] = $validChoiceMapByQuestion[$questionId][$sid];
                    }
                }

                if ($validChoices === []) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => null,
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                    continue;
                }

                $hasAnyAnswered = true;
                foreach ($validChoices as $vc) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => (int) $vc['id'],
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                }
                continue;
            }

            if ($questionType === 'multiple_choice') {
                $choiceId = isset($answer['choice_id']) ? (int) $answer['choice_id'] : 0;
                if ($choiceId <= 0) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => null,
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                    continue;
                }

                $choice = $validChoiceMapByQuestion[$questionId][$choiceId] ?? null;

                if (! is_array($choice)) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => null,
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                    continue;
                }

                $hasAnyAnswered = true;
                $normalizedAnswers[] = [
                    'question_id' => $questionId,
                    'question_type' => $questionType,
                    'choice_id' => $choiceId,
                    'answer_text' => null,
                    'answer_image' => null,
                ];
                continue;
            }

            if ($questionType === 'image') {
                $uploadedImage = $this->request->getFile('answer_image_' . $questionId);
                if (! ($uploadedImage instanceof UploadedFile) || ! $uploadedImage->isValid() || $uploadedImage->getError() === UPLOAD_ERR_NO_FILE) {
                    $normalizedAnswers[] = [
                        'question_id' => $questionId,
                        'question_type' => $questionType,
                        'choice_id' => null,
                        'answer_text' => null,
                        'answer_image' => null,
                    ];
                    continue;
                }

                $validationError = $this->validateSurveyAnswerImage($uploadedImage);
                if ($validationError !== null) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => $validationError,
                    ]);
                }

                $hasAnyAnswered = true;
                $normalizedAnswers[] = [
                    'question_id' => $questionId,
                    'question_type' => $questionType,
                    'choice_id' => null,
                    'answer_text' => null,
                    'answer_image' => $uploadedImage,
                ];
                continue;
            }

            $answerText = \App\Services\TextStandardizer::formatSurveyAnswerText(
                (string) ($answer['answer_text'] ?? ''),
                (string) ($question['question_text'] ?? ''),
                (string) ($question['analytics_key'] ?? '')
            );
            if ($answerText === '') {
                $normalizedAnswers[] = [
                    'question_id' => $questionId,
                    'question_type' => $questionType,
                    'choice_id' => null,
                    'answer_text' => null,
                    'answer_image' => null,
                ];
                continue;
            }

            $hasAnyAnswered = true;
            $normalizedAnswers[] = [
                'question_id' => $questionId,
                'question_type' => $questionType,
                'choice_id' => null,
                'answer_text' => $answerText,
                'answer_image' => null,
            ];
        }

        if (! $hasAnyAnswered) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please answer at least one survey question before submitting.',
            ]);
        }

        // Enforce that all required and pre-made questions in visited (non-skipped) sections are answered.
        // Sections skipped via configured question_logic (go_to_section / submit) are allowed to remain unanswered.
        $requiredError = $this->validateRequiredAndPreMadeAnswers($surveyId, $normalizedAnswers);
        if ($requiredError !== null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $requiredError,
            ]);
        }

        $currentUser = session('auth_user');
        $respondentEmail = $isStaffProxy
            ? $this->normalizeSurveyEmail($rawUserEmail)
            : $this->resolveRespondentEmail(is_array($currentUser) ? $currentUser : null);

        if ($isStaffProxy) {
            if ($respondentEmail === null) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'A valid target alumni email is required for staff proxy submission.',
                ]);
            }
            $proxyScopeService = new AssignmentScopeService();
            $proxyScope = $proxyScopeService->resolveCurrentUserScope();
            if (! $proxyScopeService->isGlobalScope($proxyScope)) {
                $targetAlumnus = \Config\Database::connect()->table('alumni')
                    ->where('LOWER("Email")', $respondentEmail)
                    ->get()
                    ->getRowArray();
                if (! is_array($targetAlumnus) || ! $proxyScopeService->isAlumniInScope($targetAlumnus, $proxyScope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden. You can only submit proxy responses for alumni within your assigned scope.',
                    ]);
                }
            }
        }

        $respondentName = $this->resolveRespondentName(
            is_array($currentUser) ? $currentUser : null,
            $respondentEmail,
            $raw['user_name'] ?? null
        );
        $respondentUserId = $this->resolveRespondentUserId(
            is_array($currentUser) ? $currentUser : null,
            $respondentEmail,
            $isStaffProxy
        );

        $currentBatch = $this->getSurveyCurrentBatch($survey);
        $resubmitResponseId = 0;
        if ($respondentEmail !== null) {
            $existingResponse = $this->responseModel
                ->where('survey_id', $surveyId)
                ->where('survey_number', $currentBatch)
                ->where('user_email', $respondentEmail)
                ->orderBy('id', 'DESC')
                ->first();

            if (is_array($existingResponse)) {
                $existingStatus = strtolower(trim((string) ($existingResponse['review_status'] ?? 'pending')));
                if ($isStaffProxy || in_array($existingStatus, ['rejected', 'needs_revision'], true)) {
                    $resubmitResponseId = (int) ($existingResponse['id'] ?? 0);
                } elseif (! $this->surveyAllowsMultipleResponses($survey)) {
                    return $this->response->setStatusCode(409)->setJSON([
                        'success' => false,
                        'message' => 'You already submitted this survey for the current batch.',
                    ]);
                } else {
                    // Multi-response survey in same batch: update existing cycle response cleanly under unique_response_per_batch
                    $resubmitResponseId = (int) ($existingResponse['id'] ?? 0);
                }
            }
        }

        // Check conditional mandatory Proof of Employment (Company ID or Certificate of Employment)
        // when an alumnus reports Employed or Self-Employed.
        $reportsGainfullyEmployed = false;
        if (! $isStaffProxy) {
            $choiceIdsToCheck = [];
            foreach ($normalizedAnswers as $na) {
                if (! empty($na['choice_id'])) {
                    $choiceIdsToCheck[] = (int) $na['choice_id'];
                }
            }
            $choiceTextMap = [];
            if ($choiceIdsToCheck !== []) {
                $cRows = $this->choiceModel->whereIn('id', array_values(array_unique($choiceIdsToCheck)))->findAll();
                foreach ($cRows as $cr) {
                    $choiceTextMap[(int) $cr['id']] = (string) ($cr['choice_text'] ?? '');
                }
            }
            $evalAnswers = [];
            foreach ($normalizedAnswers as $na) {
                $qRow = $questionMap[(int) $na['question_id']] ?? [];
                $evalAnswers[] = [
                    'question_text' => (string) ($qRow['question_text'] ?? ''),
                    'analytics_key' => (string) ($qRow['analytics_key'] ?? ''),
                    'choice_text'   => ! empty($na['choice_id']) ? ($choiceTextMap[(int) $na['choice_id']] ?? '') : '',
                    'answer_text'   => (string) ($na['answer_text'] ?? ''),
                ];
            }
            $employmentCls = \App\Services\AnalyticsService::classifyResponseAnswers($evalAnswers);
            $reportsGainfullyEmployed = \App\Services\AnalyticsService::isGainfullyEmployed($employmentCls);
        }

        $employmentProofFile = $this->request->getFile('employment_proof');
        $hasEmploymentProofUpload = ($employmentProofFile instanceof UploadedFile)
            && $employmentProofFile->isValid()
            && $employmentProofFile->getError() !== UPLOAD_ERR_NO_FILE;

        if (! $isStaffProxy && $reportsGainfullyEmployed && ! $hasEmploymentProofUpload) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Proof of Employment (Company ID or Certificate of Employment in JPG, PNG, or PDF up to 5 MB) is required when reporting Employed or Self-Employed.',
                'requires_employment_proof' => true,
            ]);
        }

        if ($hasEmploymentProofUpload) {
            $proofMime = strtolower((string) $employmentProofFile->getMimeType());
            if (! in_array($proofMime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Proof of Employment must be a JPG, PNG, or PDF file.',
                ]);
            }
            if (($employmentProofFile->getSize() ?? 0) > 5 * 1024 * 1024) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Proof of Employment must be 5 MB or smaller.',
                ]);
            }
        }

        $responseId = 0;
        $savedImagePaths = [];
        $employmentProofStoredPath = null;
        $this->db->transStart();

        if ($resubmitResponseId > 0) {
            $this->responseModel->update($resubmitResponseId, [
                'submitted_at'  => date('Y-m-d H:i:s'),
                'user_name'     => $respondentName,
                'user_id'       => $respondentUserId,
                'review_status' => 'pending',
            ]);
            $this->answerModel->where('response_id', $resubmitResponseId)->delete();
            $responseId = $resubmitResponseId;
        } else {
            $this->responseModel->insert([
                'survey_id' => $surveyId,
                'user_email' => $respondentEmail,
                'submitted_at' => date('Y-m-d H:i:s'),
                'survey_number' => $currentBatch,
                'user_name' => $respondentName,
                'user_id' => $respondentUserId,
                'review_status' => 'pending',
            ]);
            $responseId = (int) $this->responseModel->getInsertID();
        }

        if ($hasEmploymentProofUpload) {
            $proofOriginalName = (string) $employmentProofFile->getClientName();
            $proofStoredMime = (string) ($proofMime !== '' ? $proofMime : ($employmentProofFile->getMimeType() ?: 'application/octet-stream'));
            $proofStoredSize = (int) ($employmentProofFile->getSize() ?? 0);
            $proofExt = strtolower($employmentProofFile->getExtension() ?: $employmentProofFile->guessExtension() ?: 'pdf');
            $proofStoredName = 'emp_proof_' . $responseId . '_' . bin2hex(random_bytes(6)) . '.' . $proofExt;
            $storage = new \App\Services\SupabaseStorageService();
            if ($storage->isConfigured()) {
                $uploadedProofRef = $storage->uploadUploadedFile(
                    $employmentProofFile,
                    'employment_proof/' . $proofStoredName,
                    false,
                    true
                );
                $employmentProofStoredPath = $uploadedProofRef;
            }
            if ($employmentProofStoredPath === null) {
                $proofDir = rtrim(WRITEPATH, '\\/') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'employment_proof';
                if (! is_dir($proofDir)) {
                    mkdir($proofDir, 0750, true);
                }
                $employmentProofFile->move($proofDir, $proofStoredName, true);
                $employmentProofStoredPath = 'uploads/employment_proof/' . $proofStoredName;
            }

            $alumniForProof = $respondentEmail !== null ? $this->alumniModel->findByEmail($respondentEmail) : null;
            if (is_array($alumniForProof) && ! empty($alumniForProof['id'])) {
                $filesModel = new \App\Models\AlumniFilesModel();
                $filesModel->insert([
                    'Alumni_ID'     => (int) $alumniForProof['id'],
                    'File_Type'     => 'employment_proof',
                    'Original_Name' => $proofOriginalName,
                    'Stored_Name'   => $proofStoredName,
                    'File_Path'     => $employmentProofStoredPath,
                    'Mime_Type'     => $proofStoredMime,
                    'File_Size'     => $proofStoredSize,
                ]);
            }
        }

        foreach ($normalizedAnswers as $answer) {
            $answerImagePath = null;
            if (($answer['question_type'] ?? '') === 'image' && ($answer['answer_image'] ?? null) instanceof UploadedFile) {
                $answerImagePath = $this->storeSurveyAnswerImage(
                    $answer['answer_image'],
                    $surveyId,
                    (int) $answer['question_id'],
                    $respondentUserId ?: $respondentEmail
                );
                $savedImagePaths[] = $answerImagePath;
            }

            $this->answerModel->insert([
                'response_id' => $responseId,
                'question_id' => $answer['question_id'],
                'choice_id' => $answer['choice_id'],
                'answer_text' => $answer['answer_text'],
                'answer_image_path' => $answerImagePath,
            ]);
        }

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            foreach ($savedImagePaths as $savedImagePath) {
                $this->deleteSurveyAnswerImage($savedImagePath);
            }
            $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
            \App\Models\Activity_Model::record(
                'Survey Submission Failed',
                'surveys',
                "{$respondentName} failed to submit \"{$surveyTitle}\" due to a database error.",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                    'survey_title'       => $surveyTitle,
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to submit your survey response right now.',
            ]);
        }

        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        if (! $isStaffProxy && $respondentEmail !== null) {
            try {
                if ($this->db->fieldExists('consent_accepted_at', 'alumni')) {
                    $this->db->table('alumni')
                        ->where('LOWER("Email")', strtolower($respondentEmail))
                        ->where('consent_accepted_at IS NULL', null, false)
                        ->update(['consent_accepted_at' => date('Y-m-d H:i:s')]);
                }
            } catch (\Throwable $e) {
                log_message('debug', 'SurveyController::submitResponse consent stamp skipped: {msg}', ['msg' => $e->getMessage()]);
            }
        }
        if (! $isStaffProxy && $respondentEmail !== null) {
            (new \App\Services\AlumniInactivityService())->reactivateByEmail($respondentEmail);
        }

        \App\Models\Activity_Model::record(
            'Survey Submitted',
            'surveys',
            "{$respondentName} submitted the \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'response_id'        => $responseId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'survey_title'       => $surveyTitle,
                'status'             => 'success',
            ],
            $this->request
        );

        $saved = $this->responseModel->find($responseId);
        $surveyNumberOut = null;
        if (is_array($saved) && isset($saved['survey_number']) && $saved['survey_number'] !== null && $saved['survey_number'] !== '') {
            $surveyNumberOut = (int) $saved['survey_number'];
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Survey submitted successfully.',
            'data' => [
                'response_id' => $responseId,
                'survey_number' => $surveyNumberOut,
            ],
        ]);
    }

    public function listResponses(int $surveyId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Only administrators and coordinators can list survey responses.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $responses = $this->getStructuredResponses($surveyId);
        $total = count($responses);
        $rawPage = $this->request->getGet('page');
        $rawPerPage = $this->request->getGet('per_page');
        if ($rawPage !== null || $rawPerPage !== null) {
            $perPage = max(1, min(200, (int) ($rawPerPage ?: 50)));
            $page = max(1, (int) ($rawPage ?: 1));
            $offset = ($page - 1) * $perPage;
            return $this->response->setJSON([
                'success'    => true,
                'survey'     => $this->formatSurvey($survey, $this->getCategoriesForSurvey($surveyId)),
                'responses'  => array_slice($responses, $offset, $perPage),
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'total_pages' => max(1, (int) ceil($total / $perPage)),
                ],
            ]);
        }

        return $this->response->setJSON([
            'success'   => true,
            'survey'    => $this->formatSurvey($survey, $this->getCategoriesForSurvey($surveyId)),
            'responses' => $responses,
            'total'     => $total,
        ]);
    }

    public function getResponse(int $responseId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Survey Response Access',
                'surveys',
                "Unauthorized attempt to view survey response #{$responseId}.",
                ['affected_record_id' => (string) $responseId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. You do not have permission to view this response.',
            ]);
        }

        $response = $this->responseModel->find($responseId);
        if (! is_array($response)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        $surveyId = (int) ($response['survey_id'] ?? 0);
        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        $formattedResponse = $this->formatResponseRecord($response);
        if ($this->scopeResponsesForCurrentCoordinator([$formattedResponse]) === []) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Staff'));
        \App\Models\Activity_Model::record(
            'Viewed Survey Response',
            'surveys',
            "{$actorName} viewed survey response #{$responseId}.",
            [
                'affected_record_id' => (string) $responseId,
                'survey_id'          => $surveyId,
                'campus_id'          => (int) ($survey['campus_id'] ?? 0) ?: null,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'survey' => $this->formatSurvey($survey, $this->getCategoriesForSurvey($surveyId)),
            'response' => $formattedResponse,
        ]);
    }

    public function reviewResponse(int $responseId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $currentRole = strtolower(trim((string) (session('auth_user.role') ?? '')));
        if (! in_array($currentRole, ['coordinator', 'head_admin'], true)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Survey Response Review',
                'surveys',
                "Role '{$currentRole}' attempted to review survey response #{$responseId}.",
                ['affected_record_id' => (string) $responseId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Only coordinators may review responses.',
            ]);
        }

        $response = $this->responseModel->find($responseId);
        if (! is_array($response)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        if (! is_array($this->findScopedSurvey((int) ($response['survey_id'] ?? 0)))) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        $formattedResponse = $this->formatResponseRecord($response);
        if ($this->scopeResponsesForCurrentCoordinator([$formattedResponse]) === []) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Response not found.',
            ]);
        }

        $raw = $this->getRequestData();
        $reviewStatus = strtolower(trim((string) ($raw['review_status'] ?? '')));
        // Accept legacy 'reviewed' as 'approved' while supporting full verification workflow
        if ($reviewStatus === 'reviewed') {
            $reviewStatus = 'approved';
        }
        if (! in_array($reviewStatus, ['pending', 'approved', 'rejected', 'needs_revision'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'review_status must be "pending", "approved", "rejected", or "needs_revision".',
            ]);
        }

        $reviewComment = \App\Services\TextStandardizer::toSentenceCase((string) ($raw['review_comment'] ?? ''));
        if (in_array($reviewStatus, ['rejected', 'needs_revision'], true) && $reviewComment === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide remarks explaining why this response is rejected or needs revision.',
            ]);
        }
        $reviewerEmail = trim((string) (session('auth_user.email') ?? ''));
        $staffRow = $reviewerEmail !== ''
            ? $this->db->table('staffs')->where('Email', $reviewerEmail)->get()->getRowArray()
            : null;

        if (is_array($staffRow) && isset($staffRow['Staff_ID'])) {
            $reviewerId = (int) $staffRow['Staff_ID'];
        } else {
            // Ensure a matching staff row exists to satisfy the foreign key constraint on response_reviews.reviewer_id
            $firstName = trim((string) (session('auth_user.first_name') ?? ''));
            $lastName = trim((string) (session('auth_user.last_name') ?? ''));
            if ($firstName === '' && $lastName === '') {
                $name = trim((string) (session('auth_user.name') ?? 'Coordinator User'));
                $parts = explode(' ', $name, 2);
                $firstName = $parts[0] ?? 'Coordinator';
                $lastName = $parts[1] ?? 'User';
            }
            $this->db->table('staffs')->insert([
                'Campus_ID'     => (int) (session('auth_user.campus') ?: 1),
                'First_Name'    => \App\Services\TextStandardizer::toPersonTitleCase($firstName ?: 'Coordinator'),
                'Last_Name'     => \App\Services\TextStandardizer::toPersonTitleCase($lastName ?: 'User'),
                'Email'         => $reviewerEmail ?: ('coordinator_' . (session('auth_user.id') ?? time()) . '@ustp.edu.ph'),
                'Position'      => 'Program Coordinator',
                'Role'          => 'Coordinator',
                'Status'        => 'Active',
            ]);
            $reviewerId = (int) $this->db->insertID();
        }

        $this->db->transStart();

        $this->db->table('responses')->where('id', $responseId)->update([
            'review_status' => $reviewStatus,
        ]);

        $this->db->table('response_reviews')->insert([
            'response_id'    => $responseId,
            'reviewer_id'    => $reviewerId,
            'review_status'  => $reviewStatus,
            'review_comment' => $reviewComment !== '' ? $reviewComment : null,
            'reviewed_at'    => date('Y-m-d H:i:s'),
        ]);

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            \App\Models\Activity_Model::record(
                'Reviewed Survey Response',
                'surveys',
                "Failed to save review for survey response #{$responseId}.",
                [
                    'affected_record_id' => (string) $responseId,
                    'error_message'      => 'Database transaction failed while saving survey response review.',
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to save review right now.',
            ]);
        }

        $updatedResponse = $this->responseModel->find($responseId);
        $formatted = is_array($updatedResponse) ? $this->formatResponseRecord($updatedResponse) : $formattedResponse;

        $reviewerName = trim((string) (session('auth_user.name') ?? 'Coordinator'));
        $alumniLabel = (string) ($formatted['alumniName'] ?? $formatted['userName'] ?? 'an alumnus');
        $previousReviewStatus = (string) ($response['review_status'] ?? 'pending');
        \App\Models\Activity_Model::record(
            'Reviewed Survey Response',
            'surveys',
            "{$reviewerName} marked {$alumniLabel}'s survey response (#{$responseId}) as {$reviewStatus}.",
            [
                'affected_record_id' => (string) $responseId,
                'before'             => ['review_status' => $previousReviewStatus],
                'after'              => ['review_status' => $reviewStatus],
                'review_status'      => $reviewStatus,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => match ($reviewStatus) {
                'approved'       => 'Response approved successfully.',
                'rejected'       => 'Response rejected. The alumnus may resubmit with updated documentation.',
                'needs_revision' => 'Response flagged for revision. The alumnus may resubmit.',
                default          => 'Response marked as pending review.',
            },
            'response' => $formatted,
        ]);
    }

    public function answerImage(int $answerId): ResponseInterface
    {
        $currentRole = strtolower(trim((string) (session('auth_user.role') ?? '')));
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setBody('Unauthorized.');
        }

        $answer = $this->answerModel->find($answerId);
        if (! is_array($answer)) {
            return $this->response->setStatusCode(404)->setBody('Image not found.');
        }

        $responseRecord = $this->responseModel->find((int) ($answer['response_id'] ?? 0));
        if (! is_array($responseRecord)) {
            return $this->response->setStatusCode(404)->setBody('Image not found.');
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();

        if ($scopeService->isSelfScope($scope)) {
            $ownEmail = strtolower(trim((string) (session('auth_user.email') ?? '')));
            $respEmail = strtolower(trim((string) ($responseRecord['user_email'] ?? '')));
            if ($ownEmail === '' || $ownEmail !== $respEmail) {
                return $this->response->setStatusCode(403)->setBody('Forbidden.');
            }
        } elseif ($scopeService->isOrgScoped($scope)) {
            $formattedResponse = $this->formatResponseRecord($responseRecord);
            if ($this->scopeResponsesForCurrentCoordinator([$formattedResponse]) === []) {
                return $this->response->setStatusCode(403)->setBody('Forbidden.');
            }
        } elseif (! $scopeService->isGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setBody('Forbidden.');
        }

        $relativePath = trim((string) ($answer['answer_image_path'] ?? ''));
        if ($relativePath === '') {
            return $this->response->setStatusCode(404)->setBody('Image not found.');
        }

        if (! $scopeService->isSelfScope($scope)) {
            \App\Models\Activity_Model::record(
                'Accessed Survey Answer Attachment',
                'privacy_audit',
                "Accessed private survey answer image #{$answerId}.",
                [
                    'affected_record_id' => (string) $answerId,
                    'status'             => 'success',
                ],
                $this->request
            );
        }

        $storage = new \App\Services\SupabaseStorageService();
        if ($storage->isSupabaseReference($relativePath)) {
            $downloaded = $storage->downloadObject($relativePath);
            if (is_array($downloaded) && $downloaded['body'] !== '') {
                return $this->response
                    ->setContentType($downloaded['contentType'] ?: 'application/octet-stream')
                    ->setHeader('Cache-Control', 'private, no-store, max-age=0')
                    ->setHeader('X-Content-Type-Options', 'nosniff')
                    ->setHeader('Content-Disposition', 'inline')
                    ->setBody($downloaded['body']);
            }
            $signedUrl = $storage->createSignedUrl($relativePath, 120);
            if ($signedUrl !== null) {
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->redirect($signedUrl);
            }
            return $this->response->setStatusCode(404)->setBody('Image file unavailable.');
        }

        $absolutePath = $storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $relativePath);
        if ($absolutePath === null || ! is_file($absolutePath)) {
            return $this->response->setStatusCode(404)->setBody('Image file not found.');
        }

        $file = new File($absolutePath);

        return $this->response
            ->setContentType($file->getMimeType() ?: 'application/octet-stream')
            ->setHeader('Content-Length', (string) filesize($absolutePath))
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Disposition', 'inline')
            ->setBody((string) file_get_contents($absolutePath));
    }

    public function statistics(int $surveyId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Only administrators and coordinators can view survey statistics.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        $questions = $this->getQuestionsForSurvey($surveyId);
        $responses = $this->getStructuredResponses($surveyId);
        $totalResponses = count($responses);

        $activeAlumniBuilder = $this->alumniModel->builder()
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left')
            ->where('LOWER(alumni."Status"::text)', 'active');
        if ($scopeService->isOrgScoped($scope)) {
            $scopeService->applyAlumniScope($activeAlumniBuilder, $scope, 'alumni', 'c', 'd');
        }
        $activeAlumniCount = (int) $activeAlumniBuilder->countAllResults();
        $activeAlumniCount = max(1, $activeAlumniCount);

        $questionStats = [];
        foreach ($questions as $question) {
            $answers = [];
            foreach ($responses as $response) {
                foreach ($response['answers'] as $answer) {
                    if ((int) $answer['questionId'] === (int) $question['id']) {
                        $answers[] = $answer['value'];
                    }
                }
            }

            if (in_array($question['type'], ['text', 'image'], true)) {
                $summaryLabel = $question['type'] === 'image'
                    ? 'Image responses submitted'
                    : 'Text responses submitted';
                $textCount = count($answers);
                $questionStats[] = [
                    'questionId' => (int) $question['id'],
                    'questionText' => $question['text'],
                    'questionType' => $question['type'],
                    'categoryName' => (string) ($question['categoryName'] ?? 'Uncategorized'),
                    'textCount' => $textCount,
                    'totalAnswered' => $textCount,
                    'mean' => $totalResponses > 0 ? round(($textCount / $totalResponses) * 100, 2) : 0,
                    'answerRows' => [[
                        'answerText' => $summaryLabel,
                        'responseCount' => $textCount,
                        'mean' => $totalResponses > 0 ? round(($textCount / $totalResponses) * 100, 2) : 0,
                    ]],
                    'breakdown' => [],
                ];
                continue;
            }

            $breakdown = [];
            $options = is_array($question['options'] ?? null) ? $question['options'] : [];
            foreach ($options as $option) {
                $optionText = trim((string) $option);
                if ($optionText !== '') {
                    $breakdown[$optionText] = 0;
                }
            }

            foreach ($answers as $value) {
                $breakdown[$value] = ($breakdown[$value] ?? 0) + 1;
            }

            $totalAnswered = array_sum($breakdown);
            $answerRows = [];
            foreach ($breakdown as $answerText => $count) {
                $answerRows[] = [
                    'answerText' => $answerText,
                    'responseCount' => $count,
                    'mean' => $totalResponses > 0 ? round(($count / $totalResponses) * 100, 2) : 0,
                ];
            }

            $questionStats[] = [
                'questionId' => (int) $question['id'],
                'questionText' => $question['text'],
                'questionType' => $question['type'],
                'categoryName' => (string) ($question['categoryName'] ?? 'Uncategorized'),
                'textCount' => count($answers),
                'totalAnswered' => $totalAnswered,
                'mean' => $totalResponses > 0 ? round(($totalAnswered / $totalResponses) * 100, 2) : 0,
                'answerRows' => $answerRows,
                'breakdown' => $breakdown,
            ];
        }

        return $this->response->setJSON([
            'success' => true,
            'data' => [
                'totalResponses' => $totalResponses,
                'responseRate' => (int) round(($totalResponses / $activeAlumniCount) * 100),
                'questions' => $questionStats,
            ],
        ]);
    }

    public function batchStatistics(int $surveyId): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Only administrators and coordinators can view batch statistics.',
            ]);
        }

        $survey = $this->findScopedSurvey($surveyId);
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Survey not found.',
            ]);
        }

        // Build category-question list
        $categories = $this->getCategoriesForSurvey($surveyId);
        $allQuestions = [];
        foreach ($categories as $category) {
            foreach ($category['questions'] as $question) {
                $allQuestions[] = [
                    'questionId'   => (int) $question['id'],
                    'questionText' => (string) $question['text'],
                    'questionType' => (string) $question['type'],
                    'categoryName' => (string) $category['name'],
                    'options'      => $question['options'] ?? [],
                ];
            }
        }

        // Get responses with alumni graduation year, strictly enforcing campus + college scope
        $respBuilder = $this->db->table('responses r')
            ->select('r.id, r.user_email, a."GraduationYear"')
            ->join('alumni a', 'LOWER(a."Email") = LOWER(r.user_email)', $scopeService->isOrgScoped($scope) ? 'inner' : 'left')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', $scopeService->isOrgScoped($scope) ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
            ->where('r.survey_id', $surveyId);
        if ($scopeService->isOrgScoped($scope)) {
            $scopeService->applyAlumniScope($respBuilder, $scope, 'a', 'c', 'd');
        }
        $responseRows = $respBuilder->get()->getResultArray();

        $responseIds = array_map(static fn (array $row): int => (int) $row['id'], $responseRows);

        $responsesByBatch = [];
        foreach ($responseRows as $row) {
            $batch = $row['GraduationYear'] ?? 'Unknown';
            $responsesByBatch[$batch][] = (int) $row['id'];
        }

        // Get all answers for these responses
        $answersByResponse = [];
        if ($responseIds !== []) {
            $answerRows = $this->db->table('answers ans')
                ->select('ans.response_id, ans.question_id, ans.choice_id, ans.answer_text, c.choice_text')
                ->join('choices c', 'c.id = ans.choice_id', 'left')
                ->whereIn('ans.response_id', $responseIds)
                ->get()
                ->getResultArray();

            foreach ($answerRows as $row) {
                $rid = (int) $row['response_id'];
                $answersByResponse[$rid][] = $row;
            }
        }

        // Total alumni per batch strictly within the caller's verified scope
        $batchTotals = [];
        foreach ($this->alumniModel->getBatchSummaries($scope) as $batchSummary) {
            $batch = (string) ($batchSummary['GraduationYear'] ?? 'Unknown');
            $batchTotals[$batch] = (int) ($batchSummary['alumni_count'] ?? 0);
        }

        // Get registered batches scoped to caller's campus/college
        $registeredBatches = array_keys($batchTotals);
        if (! $scopeService->isOrgScoped($scope) || ($scope['scopeType'] ?? '') === 'campus') {
            try {
                $batchBuilder = $this->db->table('alumni_batches')
                    ->select('"GraduationYear"')
                    ->orderBy('"GraduationYear"', 'DESC');
                if (($scope['scopeType'] ?? '') === 'campus' && (int) ($scope['campus_id'] ?? 0) > 0 && $this->db->fieldExists('campus_id', 'alumni_batches')) {
                    $batchBuilder->where('campus_id', (int) $scope['campus_id']);
                }
                $batchRows = $batchBuilder->get()->getResultArray();
                foreach ($batchRows as $row) {
                    $year = $row['GraduationYear'] ?? null;
                    if ($year !== null && ! in_array((string) $year, $registeredBatches, true)) {
                        $registeredBatches[] = (string) $year;
                    }
                }
            } catch (\Exception $e) {
                // Fall back to scoped batchTotals keys
            }
        }

        // Build batch-level statistics
        $batchStats = [];
        $processedBatches = [];

        foreach ($responsesByBatch as $batch => $batchResponseIds) {
            $totalAlumni       = $batchTotals[$batch] ?? 0;
            $respondentCount   = count($batchResponseIds);
            $questionStats     = [];

            foreach ($allQuestions as $q) {
                $breakdown = [];
                foreach ($batchResponseIds as $rid) {
                    foreach ($answersByResponse[$rid] ?? [] as $answer) {
                        if ((int) $answer['question_id'] === $q['questionId']) {
                            $value = $answer['choice_text'] ?? $answer['answer_text'] ?? '';
                            $breakdown[$value] = ($breakdown[$value] ?? 0) + 1;
                        }
                    }
                }

                if (in_array($q['questionType'], ['text', 'image'], true)) {
                    $questionStats[] = [
                        'questionId'   => $q['questionId'],
                        'questionText' => $q['questionText'],
                        'questionType' => $q['questionType'],
                        'categoryName' => $q['categoryName'],
                        'textCount'    => array_sum($breakdown),
                        'breakdown'    => [],
                    ];
                } else {
                    $questionStats[] = [
                        'questionId'   => $q['questionId'],
                        'questionText' => $q['questionText'],
                        'questionType' => $q['questionType'],
                        'categoryName' => $q['categoryName'],
                        'textCount'    => array_sum($breakdown),
                        'breakdown'    => $breakdown,
                    ];
                }
            }

            $batchStats[] = [
                'batch'           => $batch,
                'totalAlumni'     => $totalAlumni,
                'respondentCount' => $respondentCount,
                'responseRate'    => $totalAlumni > 0 ? (int) round(($respondentCount / $totalAlumni) * 100) : 0,
                'questions'       => $questionStats,
            ];
            $processedBatches[] = (string) $batch;
        }

        // Add empty batches that have alumni but no responses
        foreach ($batchTotals as $batch => $totalAlumni) {
            if (! in_array((string) $batch, $processedBatches, true)) {
                $questionStats = [];
                foreach ($allQuestions as $q) {
                    $questionStats[] = [
                        'questionId'   => $q['questionId'],
                        'questionText' => $q['questionText'],
                        'questionType' => $q['questionType'],
                        'categoryName' => $q['categoryName'],
                        'textCount'    => 0,
                        'breakdown'    => [],
                    ];
                }

                $batchStats[] = [
                    'batch'           => $batch,
                    'totalAlumni'     => $totalAlumni,
                    'respondentCount' => 0,
                    'responseRate'    => 0,
                    'questions'       => $questionStats,
                ];
                $processedBatches[] = (string) $batch;
            }
        }

        // Add registered batches with 0 alumni that haven't been processed yet
        foreach ($registeredBatches as $batch) {
            if (! in_array($batch, $processedBatches, true)) {
                $questionStats = [];
                foreach ($allQuestions as $q) {
                    $questionStats[] = [
                        'questionId'   => $q['questionId'],
                        'questionText' => $q['questionText'],
                        'questionType' => $q['questionType'],
                        'categoryName' => $q['categoryName'],
                        'textCount'    => 0,
                        'breakdown'    => [],
                    ];
                }

                $batchStats[] = [
                    'batch'           => $batch,
                    'totalAlumni'     => 0,
                    'respondentCount' => 0,
                    'responseRate'    => 0,
                    'questions'       => $questionStats,
                ];
                $processedBatches[] = $batch;
            }
        }

        // Sort descending by batch year
        usort($batchStats, static fn (array $a, array $b): int => strcmp((string) $b['batch'], (string) $a['batch']));

        return $this->response->setJSON([
            'success' => true,
            'data'    => [
                'surveyId'    => $surveyId,
                'surveyTitle' => $survey['title'],
                'batches'     => $batchStats,
            ],
        ]);
    }

    private function isStaffAuthorized(): bool
    {
        return session()->has('auth_user') && strtolower((string) (session('auth_user.role') ?? '')) === 'head_admin';
    }

    /**
     * @return array<string, mixed>
     */
    private function getRequestData(): array
    {
        $contentType = strtolower($this->request->getHeaderLine('Content-Type'));

        if (str_contains($contentType, 'multipart/form-data') || str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $raw = $this->request->getPost();
            return is_array($raw) ? $raw : [];
        }

        try {
            $raw = $this->request->getJSON(true);
            if (is_array($raw)) {
                return $raw;
            }
        } catch (\Throwable) {
            // Fall back to raw/post parsing when the payload is not JSON.
        }

        $raw = $this->request->getRawInput();
        if (is_array($raw) && $raw !== []) {
            return $raw;
        }

        $raw = $this->request->getPost();
        return is_array($raw) ? $raw : [];
    }

    private function normalizeSurveyEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function resolveRespondentEmail(?array $currentUser): ?string
    {
        if (! is_array($currentUser)) {
            return null;
        }

        $role = strtolower((string) ($currentUser['role'] ?? ''));
        if ($role !== 'alumni') {
            return null;
        }

        $email = trim((string) ($currentUser['email'] ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $this->normalizeSurveyEmail($email);
    }

    private function resolveRespondentName(?array $currentUser, ?string $respondentEmail, mixed $rawUserName = null): ?string
    {
        $providedName = trim((string) $rawUserName);
        if ($providedName !== '') {
            return $providedName;
        }

        if (is_array($currentUser)) {
            $name = trim((string) ($currentUser['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }

            $firstName = trim((string) ($currentUser['first_name'] ?? ''));
            $lastName = trim((string) ($currentUser['last_name'] ?? ''));
            $suffix = trim((string) ($currentUser['suffix'] ?? ''));
            $fullName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix);
            if ($fullName !== '') {
                return $fullName;
            }
        }

        if ($respondentEmail !== null) {
            $alumni = $this->findAlumniByEmail($respondentEmail);
            if (is_array($alumni)) {
                $fullName = $this->formatAlumniName($alumni);
                if ($fullName !== '') {
                    return $fullName;
                }
            }
        }

        return null;
    }

    private function resolveRespondentUserId(?array $currentUser, ?string $respondentEmail, bool $isStaffProxy): ?string
    {
        if (! $isStaffProxy && is_array($currentUser)) {
            $currentUserAccountId = trim((string) ($currentUser['account_id'] ?? ''));
            if ($currentUserAccountId !== '') {
                return $currentUserAccountId;
            }
        }

        if ($respondentEmail === null) {
            return null;
        }

        $userAccount = $this->userAccountModel->findByEmail($respondentEmail);
        if (! is_array($userAccount)) {
            return null;
        }

        $userAccountId = trim((string) ($userAccount['account_id'] ?? ''));

        return $userAccountId !== '' ? $userAccountId : null;
    }

    /**
     * Schema managed via database/migrations/ — runtime DDL removed.
     */
    private function ensureSurveyCampusColumn(): void
    {
        // No-op: public.surveys.campus_id and its index are managed via migrations.
    }

    /**
     * Resolve the authenticated user's verified campus context from server-side records only.
     *
     * @return array{scoped: bool, campusId: int, role: string}
     */
    private function resolveAuthenticatedCampusContext(): array
    {
        $authUser = session('auth_user');
        if (! is_array($authUser)) {
            return ['scoped' => true, 'campusId' => 0, 'role' => ''];
        }

        $role = normalize_role((string) ($authUser['role'] ?? ''));
        if (is_developer_role($role)) {
            return ['scoped' => false, 'campusId' => 0, 'role' => 'developer'];
        }

        if (in_array($role, ['head_admin', 'coordinator'], true)) {
            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();
            if ($scopeService->isOrgScoped($scope) && (int) ($scope['campus_id'] ?? 0) > 0) {
                return ['scoped' => true, 'campusId' => (int) $scope['campus_id'], 'role' => $role];
            }
            return ['scoped' => true, 'campusId' => 0, 'role' => $role];
        }

        if ($role === 'alumni') {
            $email = strtolower(trim((string) ($authUser['email'] ?? '')));
            $accountId = trim((string) ($authUser['account_id'] ?? ''));

            // 1. Primary source: alumni -> colleges.Campus_ID
            $alumniBuilder = $this->db->table('alumni a')
                ->select('c."Campus_ID" AS campus_id')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'inner');
            if ($email !== '' && $accountId !== '') {
                $alumniBuilder->groupStart()
                    ->where('LOWER(a."Email")', $email)
                    ->orWhere('a.alumni_id', $accountId)
                    ->groupEnd();
            } elseif ($email !== '') {
                $alumniBuilder->where('LOWER(a."Email")', $email);
            } elseif ($accountId !== '') {
                $alumniBuilder->where('a.alumni_id', $accountId);
            } else {
                return ['scoped' => true, 'campusId' => 0, 'role' => 'alumni'];
            }
            $row = $alumniBuilder->limit(1)->get()->getRowArray();
            if (is_array($row) && (int) ($row['campus_id'] ?? 0) > 0) {
                return ['scoped' => true, 'campusId' => (int) $row['campus_id'], 'role' => 'alumni'];
            }

            // 2. Fallback: user_accounts.Campus
            if ($email !== '') {
                $ua = $this->userAccountModel->findByEmail($email);
                if (is_array($ua) && (int) ($ua['Campus'] ?? 0) > 0) {
                    return ['scoped' => true, 'campusId' => (int) $ua['Campus'], 'role' => 'alumni'];
                }
            }

            return ['scoped' => true, 'campusId' => 0, 'role' => 'alumni'];
        }

        return ['scoped' => true, 'campusId' => 0, 'role' => $role];
    }

    /**
     * Find a survey by ID only if it belongs to the authenticated user's authorized campus.
     *
     * @return array<string, mixed>|null
     */
    private function findScopedSurvey(int $surveyId): ?array
    {
        $this->ensureSurveyCampusColumn();
        $survey = $this->surveyModel->find($surveyId);
        if (! is_array($survey)) {
            return null;
        }

        $ctx = $this->resolveAuthenticatedCampusContext();
        if (! $ctx['scoped']) {
            return $survey;
        }

        $userCampusId = (int) ($ctx['campusId'] ?? 0);
        $surveyCampusId = (int) ($survey['campus_id'] ?? 0);
        if ($userCampusId <= 0 || $surveyCampusId !== $userCampusId) {
            return null;
        }

        return $survey;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function promoteDueScheduledSurveys(): void
    {
        try {
            $nowManila = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:sP');
            $this->db->table('surveys')
                ->where('survey_state', 'not posted')
                ->where('scheduled_for IS NOT NULL', null, false)
                ->where('scheduled_for <=', $nowManila)
                ->update([
                    'survey_state' => 'posted',
                    'scheduled_for' => null,
                ]);
        } catch (\Throwable $e) {
            log_message('warning', 'promoteDueScheduledSurveys skipped: ' . $e->getMessage());
        }
    }

    private function getStructuredSurveys(): array
    {
        $this->ensureSurveyCampusColumn();
        $this->promoteDueScheduledSurveys();
        $ctx = $this->resolveAuthenticatedCampusContext();

        if ($ctx['scoped']) {
            if ((int) ($ctx['campusId'] ?? 0) <= 0) {
                return [];
            }
            $surveys = $this->surveyModel
                ->where('campus_id', (int) $ctx['campusId'])
                ->orderBy('created_at', 'DESC')
                ->findAll();
        } else {
            $surveys = $this->surveyModel->orderBy('created_at', 'DESC')->findAll();
        }
        if ($surveys === []) {
            return [];
        }

        $currentUser = session('auth_user');
        $alumniEmail = null;
        $isAlumni = is_array($currentUser) && strtolower((string) ($currentUser['role'] ?? '')) === 'alumni';
        if ($isAlumni) {
            $alumniEmail = $this->resolveRespondentEmail($currentUser);
            $surveys = array_values(array_filter($surveys, function (array $survey): bool {
                return $this->getSurveyState($survey) === 'posted';
            }));

            if ($surveys === []) {
                return [];
            }
        }

        $responseCountBySurveyId = [];
        $currentBatchResponseBySurvey = [];
        $latestReviewStatusBySurvey = [];
        $latestReviewCommentBySurvey = [];
        if ($alumniEmail !== null) {
            $respRows = $this->responseModel->where('user_email', $alumniEmail)->orderBy('id', 'DESC')->findAll();
            $latestRespIds = [];
            foreach ($respRows as $row) {
                $sid = (int) $row['survey_id'];
                $sNum = max(1, (int) ($row['survey_number'] ?? 1));
                $revStatus = strtolower(trim((string) ($row['review_status'] ?? 'pending')));
                $responseCountBySurveyId[$sid] = ($responseCountBySurveyId[$sid] ?? 0) + 1;
                if (! isset($latestReviewStatusBySurvey[$sid][$sNum])) {
                    $latestReviewStatusBySurvey[$sid][$sNum] = $revStatus;
                    $latestRespIds[] = (int) $row['id'];
                }
                if (! in_array($revStatus, ['rejected', 'needs_revision'], true)) {
                    $currentBatchResponseBySurvey[$sid][$sNum] = true;
                }
            }
            if ($latestRespIds !== []) {
                try {
                    $rrRows = $this->db->table('response_reviews')
                        ->select('response_id, review_comment')
                        ->whereIn('response_id', $latestRespIds)
                        ->orderBy('reviewed_at', 'DESC')
                        ->get()
                        ->getResultArray();
                    $commentByRespId = [];
                    foreach ($rrRows as $rr) {
                        $rid = (int) ($rr['response_id'] ?? 0);
                        if ($rid > 0 && ! isset($commentByRespId[$rid])) {
                            $commentByRespId[$rid] = (string) ($rr['review_comment'] ?? '');
                        }
                    }
                    foreach ($respRows as $row) {
                        $sid = (int) $row['survey_id'];
                        $sNum = max(1, (int) ($row['survey_number'] ?? 1));
                        if (! isset($latestReviewCommentBySurvey[$sid][$sNum]) && isset($commentByRespId[(int) $row['id']])) {
                            $latestReviewCommentBySurvey[$sid][$sNum] = $commentByRespId[(int) $row['id']];
                        }
                    }
                } catch (\Throwable $e) {
                    log_message('debug', 'SurveyController::getStructuredSurveys review comment lookup skipped: {msg}', ['msg' => $e->getMessage()]);
                }
            }
        }

        $surveyIds = array_map(static fn (array $survey): int => (int) $survey['id'], $surveys);
        $categoriesBySurvey = $this->getCategoriesForSurveyIds($surveyIds);

        return array_map(function (array $survey) use ($categoriesBySurvey, $responseCountBySurveyId, $currentBatchResponseBySurvey, $latestReviewStatusBySurvey, $latestReviewCommentBySurvey, $alumniEmail): array {
            $surveyId = (int) $survey['id'];
            $formatted = $this->formatSurvey($survey, $categoriesBySurvey[$surveyId] ?? []);
            $currentBatch = $this->getSurveyCurrentBatch($survey);
            $cnt = $alumniEmail !== null ? ($responseCountBySurveyId[$surveyId] ?? 0) : 0;
            $respondedAlready = $alumniEmail !== null && ! empty($currentBatchResponseBySurvey[$surveyId][$currentBatch]);
            $revStatus = $latestReviewStatusBySurvey[$surveyId][$currentBatch] ?? null;
            $revComment = $latestReviewCommentBySurvey[$surveyId][$currentBatch] ?? null;

            $formatted['responseCount'] = $cnt;
            $formatted['alreadyResponded'] = $respondedAlready;
            $formatted['latestReviewStatus'] = $revStatus;
            $formatted['latestReviewComment'] = $revComment;
            $formatted['canResubmit'] = in_array((string) $revStatus, ['rejected', 'needs_revision'], true);

            return $formatted;
        }, $surveys);
    }

    /**
     * @param array<int> $surveyIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function getCategoriesForSurveyIds(array $surveyIds): array
    {
        $surveyIds = array_values(array_filter(array_map('intval', $surveyIds), static fn (int $id): bool => $id > 0));
        if ($surveyIds === []) {
            return [];
        }

        $categoryRows = $this->categoryModel
            ->whereIn('survey_id', $surveyIds)
            ->orderBy('order_number', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();

        if ($categoryRows === []) {
            return [];
        }

        $categoryIds = array_map(static fn (array $category): int => (int) $category['id'], $categoryRows);
        $questionRows = $this->questionModel
            ->whereIn('category_id', $categoryIds)
            ->orderBy('id', 'ASC')
            ->findAll();

        $questionIds = array_map(static fn (array $question): int => (int) $question['id'], $questionRows);
        $choiceRows = $questionIds === []
            ? []
            : $this->choiceModel->whereIn('question_id', $questionIds)->orderBy('id', 'ASC')->findAll();

        $choicesByQuestion = [];
        foreach ($choiceRows as $choice) {
            $choicesByQuestion[(int) $choice['question_id']][] = [
                'id' => (int) $choice['id'],
                'text' => (string) $choice['choice_text'],
            ];
        }

        $logicRows = $questionIds === []
            ? []
            : $this->db->table('question_logic')->whereIn('question_id', $questionIds)->get()->getResultArray();

        $logicByQuestion = [];
        foreach ($logicRows as $logic) {
            $logicByQuestion[(int) $logic['question_id']][] = $logic;
        }

        $questionsByCategory = [];
        foreach ($questionRows as $question) {
            $questionId = (int) $question['id'];
            $choices = $choicesByQuestion[$questionId] ?? [];
            
            $choiceIdToOptionIndex = [];
            foreach ($choices as $index => $c) {
                $choiceIdToOptionIndex[(int) $c['id']] = $index;
            }

            $qLogicRules = [];
            $hasLogic = false;
            if (isset($logicByQuestion[$questionId])) {
                foreach ($logicByQuestion[$questionId] as $rule) {
                    $cId = (int) $rule['choice_id'];
                    if (isset($choiceIdToOptionIndex[$cId])) {
                        $qLogicRules[] = [
                            'optionIndex' => $choiceIdToOptionIndex[$cId],
                            'action' => (string) $rule['action'],
                            'targetCatId' => $rule['target_category_id'] !== null ? (int) $rule['target_category_id'] : null,
                        ];
                        $hasLogic = true;
                    }
                }
            }

            usort($qLogicRules, static fn ($a, $b) => $a['optionIndex'] <=> $b['optionIndex']);

            $questionsByCategory[(int) $question['category_id']][] = [
                'id' => $questionId,
                'text' => (string) $question['question_text'],
                'type' => (string) $question['question_type'],
                'required' => filter_var($question['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'analyticsKey' => isset($question['analytics_key']) && trim((string) $question['analytics_key']) !== ''
                    ? trim((string) $question['analytics_key'])
                    : null,
                'categoryId' => (int) $question['category_id'],
                'options' => array_map(static fn (array $choice): string => $choice['text'], $choices),
                'choices' => $choices,
                'ratingMin' => isset($question['rating_min']) ? (int) $question['rating_min'] : null,
                'ratingMax' => isset($question['rating_max']) ? (int) $question['rating_max'] : null,
                'ratingMinLabel' => isset($question['rating_min_label']) ? (string) $question['rating_min_label'] : null,
                'ratingMaxLabel' => isset($question['rating_max_label']) ? (string) $question['rating_max_label'] : null,
                'logic' => [
                    'enabled' => $hasLogic,
                    'rules' => $qLogicRules,
                ],
            ];
        }

        $categoriesBySurvey = [];
        foreach ($categoryRows as $category) {
            $categoryId = (int) $category['id'];
            $categoriesBySurvey[(int) $category['survey_id']][] = [
                'id' => $categoryId,
                'name' => (string) $category['category_name'],
                'description' => (string) ($category['description'] ?? ''),
                'orderNumber' => isset($category['order_number']) ? (int) $category['order_number'] : 1,
                'questions' => $questionsByCategory[$categoryId] ?? [],
            ];
        }

        return $categoriesBySurvey;
    }

    /**
     * Walks the survey sections following configured question_logic rules (go_to_section / submit)
     * and ensures every required or pre-made question in visited sections has a non-empty answer.
     * Sections skipped by branching logic are allowed to remain unanswered.
     *
     * @param array<int, array<string, mixed>> $normalizedAnswers
     */
    private function validateRequiredAndPreMadeAnswers(int $surveyId, array $normalizedAnswers): ?string
    {
        $categories = $this->getCategoriesForSurvey($surveyId);
        if ($categories === []) {
            return null;
        }

        $answerByQid = [];
        foreach ($normalizedAnswers as $ans) {
            $qid = (int) ($ans['question_id'] ?? 0);
            if ($qid > 0) {
                $answerByQid[$qid] = $ans;
            }
        }

        $totalCategories = count($categories);
        $currentIndex = 0;
        $visited = [];

        while ($currentIndex >= 0 && $currentIndex < $totalCategories && ! isset($visited[$currentIndex])) {
            $visited[$currentIndex] = true;
            $category = $categories[$currentIndex];
            $questions = is_array($category['questions'] ?? null) ? $category['questions'] : [];

            foreach ($questions as $question) {
                $qId = (int) ($question['id'] ?? 0);
                $qText = trim((string) ($question['text'] ?? ''));
                $qAnalyticsKey = trim((string) ($question['analyticsKey'] ?? $question['analytics_key'] ?? ''));

                $isRequired = filter_var($question['required'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    || \App\Services\AnalyticsService::isProtectedPreMadeQuestion($qText, $qAnalyticsKey);

                if (! $isRequired) {
                    continue;
                }

                $submitted = $answerByQid[$qId] ?? null;
                $hasValue = is_array($submitted) && (
                    ! empty($submitted['choice_id'])
                    || (isset($submitted['answer_text']) && trim((string) $submitted['answer_text']) !== '')
                    || ! empty($submitted['answer_image'])
                );

                if (! $hasValue) {
                    return 'Please answer the required question: "' . ($qText !== '' ? $qText : ('Question #' . $qId)) . '"';
                }
            }

            // Evaluate section branching logic (go_to_section / submit) for multiple-choice questions
            $nextIndex = $currentIndex + 1;
            $submitNow = false;

            foreach ($questions as $question) {
                if (($question['type'] ?? '') !== 'multiple_choice') {
                    continue;
                }
                $logic = $question['logic'] ?? null;
                if (! is_array($logic) || empty($logic['enabled']) || ! is_array($logic['rules'] ?? null)) {
                    continue;
                }

                $qId = (int) ($question['id'] ?? 0);
                $choiceId = (int) ($answerByQid[$qId]['choice_id'] ?? 0);
                if ($choiceId <= 0) {
                    continue;
                }

                $choices = is_array($question['choices'] ?? null) ? $question['choices'] : [];
                $choiceIndex = -1;
                foreach ($choices as $idx => $ch) {
                    if ((int) ($ch['id'] ?? 0) === $choiceId) {
                        $choiceIndex = (int) $idx;
                        break;
                    }
                }
                if ($choiceIndex < 0) {
                    continue;
                }

                foreach ($logic['rules'] as $rule) {
                    if ((int) ($rule['optionIndex'] ?? -1) !== $choiceIndex) {
                        continue;
                    }
                    $action = (string) ($rule['action'] ?? 'continue');
                    if ($action === 'submit') {
                        $submitNow = true;
                        break 2;
                    }
                    if ($action === 'go_to_section') {
                        $targetIdx = -1;
                        $targetCatId = $rule['targetCatId'] ?? null;
                        if ($targetCatId !== null && $targetCatId !== '') {
                            foreach ($categories as $cIdx => $catItem) {
                                if ((string) ($catItem['id'] ?? '') === (string) $targetCatId) {
                                    $targetIdx = (int) $cIdx;
                                    break;
                                }
                            }
                        }
                        if ($targetIdx < 0 && isset($rule['targetCatIndex']) && $rule['targetCatIndex'] !== null) {
                            $candidate = (int) $rule['targetCatIndex'];
                            if ($candidate >= 0 && $candidate < $totalCategories) {
                                $targetIdx = $candidate;
                            }
                        }
                        if ($targetIdx >= 0) {
                            $nextIndex = $targetIdx;
                            break 2;
                        }
                    }
                }
            }

            if ($submitNow) {
                break;
            }
            $currentIndex = $nextIndex;
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCategoriesForSurvey(int $surveyId): array
    {
        return $this->getCategoriesForSurveyIds([$surveyId])[$surveyId] ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getQuestionsForSurvey(int $surveyId): array
    {
        $categories = $this->getCategoriesForSurvey($surveyId);
        $questions = [];
        foreach ($categories as $category) {
            foreach ($category['questions'] as $question) {
                $question['categoryName'] = (string) ($category['name'] ?? '');
                $questions[] = $question;
            }
        }

        return $questions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getStructuredResponses(int $surveyId): array
    {
        $responses = $this->responseModel
            ->where('survey_id', $surveyId)
            ->orderBy('survey_number', 'DESC')
            ->orderBy('submitted_at', 'DESC')
            ->findAll();

        $formattedResponses = $this->formatResponseRecords($responses);

        return $this->scopeResponsesForCurrentCoordinator($formattedResponses);
    }

    /**
     * Limit survey responses to the logged-in Head Admin's campus or
     * Coordinator's Campus -> College assignment.
     * Developers and Alumni retain their existing visibility.
     *
     * @param array<int, array<string, mixed>> $responses
     * @return array<int, array<string, mixed>>
     */
    private function scopeResponsesForCurrentCoordinator(array $responses): array
    {
        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();

        // Only verified Developer accounts have unrestricted global visibility
        if ($scopeService->isGlobalScope($scope)) {
            return $responses;
        }

        // Fail closed for denied or alumni ('self') scopes on administrative response listings
        if (! $scopeService->isOrgScoped($scope)) {
            return [];
        }

        return array_values(array_filter($responses, static function (array $response) use ($scopeService, $scope): bool {
            $collegeId = (int) ($response['collegeId'] ?? 0);
            $departmentId = (int) ($response['departmentId'] ?? 0);

            if ($collegeId > 0 || $departmentId > 0) {
                return $scopeService->isAlumniInScope([
                    'College_ID'    => $collegeId,
                    'Department_ID' => $departmentId,
                ], $scope);
            }

            // Fallback name match only if IDs were not present on the formatted response
            if (($scope['role'] ?? '') === 'coordinator') {
                return strcasecmp(trim((string) ($response['college'] ?? '')), (string) ($scope['college_name'] ?? '')) === 0;
            }

            return false;
        }));
    }

    /**
     * @param array<int, array<string, mixed>> $responses
     * @return array<int, array<string, mixed>>
     */
    private function formatResponseRecords(array $responses): array
    {
        if ($responses === []) {
            return [];
        }

        $responseIds = [];
        $normalizedEmails = [];
        foreach ($responses as $response) {
            $responseId = (int) ($response['id'] ?? 0);
            if ($responseId > 0) {
                $responseIds[] = $responseId;
            }

            $userEmailRaw = isset($response['user_email']) ? trim((string) $response['user_email']) : '';
            if ($userEmailRaw !== '') {
                $normalizedEmails[$this->normalizeSurveyEmail($userEmailRaw)] = true;
            }
        }

        $responseIds = array_values(array_unique($responseIds));
        $emailKeys = array_keys($normalizedEmails);

        // 1. Batch-load alumni records by email
        $alumniByEmail = [];
        if ($emailKeys !== []) {
            $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'alumni.suffix, ' : '';
            $alumniRows = $this->alumniModel->builder()
                ->select('alumni.id, alumni.alumni_id, alumni.FirstName, alumni.LastName, ' . $suffixSelect . 'alumni.Email, alumni.GraduationYear, alumni.Status, alumni.College_ID, alumni.Department_ID, alumni.Province, alumni.Municipality, alumni.Barangay, alumni.Contact_Number, c.College_Name AS College, d.Department_Name AS Course')
                ->join('colleges c', 'c.College_ID = alumni.College_ID', 'left')
                ->join('departments d', 'd.Department_ID = alumni.Department_ID', 'left')
                ->whereIn('LOWER(alumni."Email")', $emailKeys)
                ->get()
                ->getResultArray();

            foreach ($alumniRows as $alumniRow) {
                $emailKey = $this->normalizeSurveyEmail((string) ($alumniRow['Email'] ?? ''));
                if ($emailKey !== '' && ! isset($alumniByEmail[$emailKey])) {
                    $alumniByEmail[$emailKey] = $alumniRow;
                }
            }
        }

        // 2. Batch-load answers for all responses
        $answersByResponseId = [];
        if ($responseIds !== []) {
            $answerRows = $this->db->table('answers a')
                ->select('a.id, a.response_id, a.question_id, a.choice_id, a.answer_text, a.answer_image_path, q.question_text, q.question_type, c.choice_text, cat.category_name')
                ->join('questions q', 'q.id = a.question_id', 'left')
                ->join('categories cat', 'cat.id = q.category_id', 'left')
                ->join('choices c', 'c.id = a.choice_id', 'left')
                ->whereIn('a.response_id', $responseIds)
                ->orderBy('a.id', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($answerRows as $answerRow) {
                $answersByResponseId[(int) $answerRow['response_id']][] = $answerRow;
            }
        }

        // 3. Batch-load latest review for all responses
        $latestReviewByResponseId = [];
        if ($responseIds !== []) {
            $reviewRows = $this->db->table('response_reviews rr')
                ->select('rr.response_id, rr.review_status, rr.review_comment, rr.reviewed_at, s.First_Name, s.Last_Name, u.First_Name as user_first_name, u.Last_Name as user_last_name')
                ->join('staffs s', 's.Staff_ID = rr.reviewer_id', 'left')
                ->join('user_accounts u', 'u.Email = s.Email', 'left')
                ->whereIn('rr.response_id', $responseIds)
                ->orderBy('rr.reviewed_at', 'DESC')
                ->get()
                ->getResultArray();

            foreach ($reviewRows as $reviewRow) {
                $rid = (int) $reviewRow['response_id'];
                if (! isset($latestReviewByResponseId[$rid])) {
                    $latestReviewByResponseId[$rid] = $reviewRow;
                }
            }
        }

        // 4. Batch-load Proof of Employment existence for matched alumni (zero N+1)
        $hasProofByAlumniId = [];
        $matchedAlumniIds = array_values(array_unique(array_filter(array_map(
            static fn (array $al): int => (int) ($al['id'] ?? 0),
            array_values($alumniByEmail)
        ))));
        if ($matchedAlumniIds !== []) {
            $proofRows = $this->db->table('alumni_files')
                ->select('"Alumni_ID"')
                ->where('File_Type', 'employment_proof')
                ->whereIn('Alumni_ID', $matchedAlumniIds)
                ->get()
                ->getResultArray();
            foreach ($proofRows as $pr) {
                $aid = (int) ($pr['Alumni_ID'] ?? 0);
                if ($aid > 0) {
                    $hasProofByAlumniId[$aid] = true;
                }
            }
        }

        return array_map(function (array $response) use ($alumniByEmail, $answersByResponseId, $latestReviewByResponseId, $hasProofByAlumniId): array {
            $responseId = (int) $response['id'];
            $userEmailRaw = isset($response['user_email']) ? trim((string) $response['user_email']) : '';
            $userEmail = $userEmailRaw !== '' ? $userEmailRaw : null;
            $respondentEmail = $userEmail !== null ? $this->normalizeSurveyEmail($userEmail) : null;
            $alumni = $respondentEmail !== null ? ($alumniByEmail[$respondentEmail] ?? null) : null;
            $alumniId = is_array($alumni) && isset($alumni['id']) ? (int) $alumni['id'] : null;

            $storedName = isset($response['user_name']) ? trim((string) $response['user_name']) : '';
            $resolvedName = $storedName !== ''
                ? $storedName
                : (is_array($alumni) ? $this->formatAlumniName($alumni) : '');
            if ($resolvedName === '') {
                $resolvedName = $respondentEmail ?? 'Alumni User';
            }

            $firstName = is_array($alumni) ? trim((string) ($alumni['FirstName'] ?? '')) : '';
            $lastName = is_array($alumni) ? trim((string) ($alumni['LastName'] ?? '')) : '';
            if ($firstName === '' && $lastName === '') {
                $nameParts = preg_split('/\s+/', trim($resolvedName)) ?: [];
                $firstName = (string) array_shift($nameParts);
                $lastName = implode(' ', $nameParts);
            }

            $answers = $answersByResponseId[$responseId] ?? [];

            $surveyNum = isset($response['survey_number']) && $response['survey_number'] !== null && $response['survey_number'] !== ''
                ? (int) $response['survey_number']
                : null;

            $reviewStatus = (string) ($response['review_status'] ?? 'pending');
            $latestReview = $latestReviewByResponseId[$responseId] ?? null;

            $latestReviewFormatted = null;
            if (is_array($latestReview)) {
                $reviewerName = trim(($latestReview['First_Name'] ?? $latestReview['user_first_name'] ?? '') . ' ' . ($latestReview['Last_Name'] ?? $latestReview['user_last_name'] ?? ''));
                $latestReviewFormatted = [
                    'reviewStatus'   => (string) ($latestReview['review_status'] ?? ''),
                    'reviewComment'  => (string) ($latestReview['review_comment'] ?? ''),
                    'reviewedAt'     => (string) ($latestReview['reviewed_at'] ?? ''),
                    'reviewerName'   => $reviewerName !== '' ? $reviewerName : 'Coordinator',
                ];
            }

            return [
                'id' => $responseId,
                'surveyId' => (int) $response['survey_id'],
                'surveyNumber' => $surveyNum,
                'alumniId' => $alumniId,
                'alumniRecordId' => is_array($alumni) ? (string) ($alumni['alumni_id'] ?? '') : '',
                'collegeId' => is_array($alumni) ? (int) ($alumni['College_ID'] ?? 0) : 0,
                'departmentId' => is_array($alumni) ? (int) ($alumni['Department_ID'] ?? 0) : 0,
                'college' => is_array($alumni) ? (string) ($alumni['College'] ?? '') : '',
                'course' => is_array($alumni) ? (string) ($alumni['Course'] ?? '') : '',
                'graduationYear' => is_array($alumni) ? (string) ($alumni['GraduationYear'] ?? '') : '',
                'respondentEmail' => $respondentEmail,
                'userName' => $resolvedName,
                'alumniName' => $resolvedName,
                'firstName' => $firstName,
                'lastName' => $lastName,
                'submittedAt' => (string) ($response['submitted_at'] ?? ''),
                'reviewStatus' => $reviewStatus,
                'latestReview' => $latestReviewFormatted,
                'hasEmploymentProof' => $alumniId !== null && ! empty($hasProofByAlumniId[$alumniId]),
                'employmentProofUrl' => ($alumniId !== null && ! empty($hasProofByAlumniId[$alumniId]))
                    ? base_url('alumni/employment-proof?alumni_id=' . $alumniId)
                    : null,
                'answers' => array_map(function (array $answer): array {
                    $imagePath = trim((string) ($answer['answer_image_path'] ?? ''));
                    $value = $answer['choice_text'] ?? $answer['answer_text'] ?? '';
                    if ($imagePath !== '') {
                        $value = basename($imagePath);
                    }
                    return [
                        'id' => (int) $answer['id'],
                        'questionId' => (int) $answer['question_id'],
                        'questionText' => (string) ($answer['question_text'] ?? ''),
                        'questionType' => (string) ($answer['question_type'] ?? ''),
                        'categoryName' => (string) ($answer['category_name'] ?? ''),
                        'choiceId' => isset($answer['choice_id']) && $answer['choice_id'] !== null ? (int) $answer['choice_id'] : null,
                        'value' => (string) $value,
                        'imageUrl' => $imagePath !== '' ? $this->getSurveyAnswerImageUrl((int) $answer['id'], $imagePath) : null,
                    ];
                }, $answers),
            ];
        }, $responses);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function formatResponseRecord(array $response): array
    {
        return $this->formatResponseRecords([$response])[0];
    }

    /**
     * @param array<string, mixed> $survey
     * @param array<int, array<string, mixed>> $categories
     * @return array<string, mixed>
     */
    private function formatSurvey(array $survey, array $categories): array
    {
        $status = strtolower(trim((string) ($survey['status'] ?? 'open')));
        if (! in_array($status, ['open', 'closed'], true)) {
            $status = 'open';
        }

        $questions = [];
        foreach ($categories as $category) {
            foreach ($category['questions'] as $question) {
                $question['categoryName'] = (string) ($category['name'] ?? '');
                $questions[] = $question;
            }
        }

        return [
            'id' => (int) $survey['id'],
            'title' => (string) $survey['title'],
            'description' => (string) ($survey['description'] ?? ''),
            'createdAt' => (string) ($survey['created_at'] ?? ''),
            'status' => $status,
            'surveyState' => $this->getSurveyState($survey),
            'allowMultipleResponses' => $this->surveyAllowsMultipleResponses($survey),
            'currentBatch' => $this->getSurveyCurrentBatch($survey),
            'openDateTime' => $this->normalizeSurveyDatetime($survey['open_datetime'] ?? null),
            'closeDateTime' => $this->normalizeSurveyDatetime($survey['close_datetime'] ?? null),
            'scheduledFor' => $this->normalizeSurveyDatetime($survey['scheduled_for'] ?? null),
            'isAcceptingResponses' => $this->isSurveyOpenForResponses($survey),
            'categories' => $categories,
            'questions' => $questions,
        ];
    }

    private function surveyAllowsMultipleResponses(array $survey): bool
    {
        return filter_var($survey['allow_multiple_responses'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function getSurveyState(array $survey): string
    {
        $state = strtolower(trim((string) ($survey['survey_state'] ?? 'not posted')));
        return in_array($state, ['posted', 'not posted'], true) ? $state : 'not posted';
    }

    private function getSurveyCurrentBatch(array $survey): int
    {
        return max(1, (int) ($survey['current_batch'] ?? 1));
    }

    private function normalizeSurveyDatetime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        $timestamp = strtotime($text);
        if ($timestamp === false) {
            return null;
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAlumniByEmail(string $email): ?array
    {
        $normalized = $this->normalizeSurveyEmail($email);

        return $this->alumniModel->findByEmail($normalized)
            ?? $this->alumniModel->findByEmail($email);
    }

    /**
     * @param array<string, mixed> $alumni
     */
    private function formatAlumniName(array $alumni): string
    {
        return \App\Models\AlumniModel::formatFullName(
            (string) ($alumni['FirstName'] ?? ''),
            (string) ($alumni['LastName'] ?? ''),
            isset($alumni['suffix']) ? (string) $alumni['suffix'] : null
        );
    }

    private function isSurveyOpenForResponses(array $survey): bool
    {
        if ($this->getSurveyState($survey) !== 'posted') {
            return false;
        }

        $status = strtolower(trim((string) ($survey['status'] ?? 'open')));
        if (! ($status === '' || $status === 'open')) {
            return false;
        }

        $now = time();
        $openAt = $this->normalizeSurveyDatetime($survey['open_datetime'] ?? null);
        $closeAt = $this->normalizeSurveyDatetime($survey['close_datetime'] ?? null);

        if ($openAt !== null) {
            $openTimestamp = strtotime($openAt);
            if ($openTimestamp !== false && $now < $openTimestamp) {
                return false;
            }
        }

        if ($closeAt !== null) {
            $closeTimestamp = strtotime($closeAt);
            if ($closeTimestamp !== false && $now > $closeTimestamp) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getQuestionById(int $questionId): ?array
    {
        $question = $this->db->table('questions q')
            ->select('q.*, c.category_name, c.survey_id')
            ->join('categories c', 'c.id = q.category_id', 'left')
            ->where('q.id', $questionId)
            ->get()
            ->getRowArray();

        if (! is_array($question)) {
            return null;
        }

        $choices = $this->choiceModel
            ->where('question_id', $questionId)
            ->orderBy('id', 'ASC')
            ->findAll();
        $logicRows = $this->db->table('question_logic')->where('question_id', $questionId)->get()->getResultArray();
        $choiceIdToOptionIndex = [];
        foreach ($choices as $index => $c) {
            $choiceIdToOptionIndex[(int) $c['id']] = $index;
        }

        $qLogicRules = [];
        $hasLogic = false;
        foreach ($logicRows as $rule) {
            $cId = (int) $rule['choice_id'];
            if (isset($choiceIdToOptionIndex[$cId])) {
                $qLogicRules[] = [
                    'optionIndex' => $choiceIdToOptionIndex[$cId],
                    'action' => (string) $rule['action'],
                    'targetCatId' => $rule['target_category_id'] !== null ? (int) $rule['target_category_id'] : null,
                ];
                $hasLogic = true;
            }
        }
        usort($qLogicRules, static fn ($a, $b) => $a['optionIndex'] <=> $b['optionIndex']);

        return [
            'id' => (int) $question['id'],
            'text' => (string) $question['question_text'],
            'type' => (string) $question['question_type'],
            'required' => (bool) ($question['is_required'] ?? false),
            'analyticsKey' => isset($question['analytics_key']) && trim((string) $question['analytics_key']) !== ''
                ? trim((string) $question['analytics_key'])
                : null,
            'categoryId' => (int) $question['category_id'],
            'categoryName' => (string) ($question['category_name'] ?? ''),
            'surveyId' => (int) ($question['survey_id'] ?? 0),
            'options' => array_map(static fn (array $choice): string => (string) $choice['choice_text'], $choices),
            'choices' => array_map(static fn (array $choice): array => [
                'id' => (int) $choice['id'],
                'text' => (string) $choice['choice_text'],
            ], $choices),
            'ratingMin' => isset($question['rating_min']) ? (int) $question['rating_min'] : null,
            'ratingMax' => isset($question['rating_max']) ? (int) $question['rating_max'] : null,
            'ratingMinLabel' => isset($question['rating_min_label']) ? (string) $question['rating_min_label'] : null,
            'ratingMaxLabel' => isset($question['rating_max_label']) ? (string) $question['rating_max_label'] : null,
            'logic' => [
                'enabled' => $hasLogic,
                'rules' => $qLogicRules,
            ],
        ];
    }

    /**
     * @param mixed $categories
     * @return array<int, array<string, mixed>>
     */
    private function normalizeCategoriesInput(mixed $categories): array
    {
        if (is_string($categories)) {
            $decoded = json_decode($categories, true);
            $categories = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($categories)) {
            return [];
        }

        $normalized = [];
        foreach ($categories as $category) {
            if (! is_array($category)) {
                continue;
            }

            $questions = [];
            $rawQuestions = $category['questions'] ?? [];
            if (is_string($rawQuestions)) {
                $decodedQuestions = json_decode($rawQuestions, true);
                $rawQuestions = is_array($decodedQuestions) ? $decodedQuestions : [];
            }

            if (is_array($rawQuestions)) {
                foreach ($rawQuestions as $question) {
                    if (! is_array($question)) {
                        continue;
                    }

                    $qTextClean = trim((string) ($question['text'] ?? $question['question_text'] ?? ''));
                    $rawAnalyticsKey = trim((string) ($question['analyticsKey'] ?? $question['analytics_key'] ?? ''));
                    if ($rawAnalyticsKey === '') {
                        $inferredKey = \App\Services\AnalyticsService::inferPreMadeAnalyticsKey($qTextClean);
                        $rawAnalyticsKey = $inferredKey ?? '';
                    }
                    $qData = [
                        'id' => isset($question['id']) ? (int) $question['id'] : null,
                        'text' => $qTextClean,
                        'type' => trim((string) ($question['type'] ?? $question['question_type'] ?? '')),
                        'required' => isset($question['required']) ? (bool) filter_var($question['required'], FILTER_VALIDATE_BOOLEAN) : false,
                        'analyticsKey' => $rawAnalyticsKey !== '' ? substr($rawAnalyticsKey, 0, 64) : null,
                        'analytics_key' => $rawAnalyticsKey !== '' ? substr($rawAnalyticsKey, 0, 64) : null,
                        'options' => $this->normalizeQuestionOptions($question['options'] ?? []),
                    ];

                    if ($qData['type'] === 'rating') {
                        $qData['ratingMin'] = isset($question['ratingMin']) ? (int) $question['ratingMin'] : 1;
                        $qData['ratingMax'] = isset($question['ratingMax']) ? (int) $question['ratingMax'] : 5;
                        $qData['ratingMinLabel'] = isset($question['ratingMinLabel']) ? trim((string) $question['ratingMinLabel']) : '';
                        $qData['ratingMaxLabel'] = isset($question['ratingMaxLabel']) ? trim((string) $question['ratingMaxLabel']) : '';
                    }

                    if ($qData['type'] === 'multiple_choice' && isset($question['logic']) && is_array($question['logic'])) {
                        $qData['logic'] = [
                            'enabled' => filter_var($question['logic']['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                            'rules' => is_array($question['logic']['rules'] ?? null) ? $question['logic']['rules'] : [],
                        ];
                    }

                    $questions[] = $qData;
                }
            }

            $normalized[] = [
                'id' => isset($category['id']) ? (int) $category['id'] : null,
                'name' => trim((string) ($category['name'] ?? $category['category_name'] ?? '')),
                'description' => trim((string) ($category['description'] ?? '')),
                'questions' => $questions,
            ];
        }

        return $normalized;
    }

    /**
     * @param mixed $options
     * @return array<int, string>
     */
    private function normalizeQuestionOptions(mixed $options): array
    {
        if (is_string($options)) {
            $decoded = json_decode($options, true);
            if (is_array($decoded)) {
                $options = $decoded;
            } else {
                $options = explode(',', $options);
            }
        }

        if (! is_array($options)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($value): string => trim((string) $value),
            $options
        ), static fn (string $value): bool => $value !== ''));
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return list<string>
     */
    private function validateSurveyWizardPayload(
        string $title,
        string $description,
        ?string $openDatetime,
        ?string $closeDatetime,
        array $categories,
        bool $allowPastDates = false
    ): array {
        $errors = [];

        if ($title === '') {
            $errors[] = 'Survey name is required';
        } elseif (strlen($title) > 200) {
            $errors[] = 'Survey name must be under 200 characters';
        }

        if (strlen($description) > 2000) {
            $errors[] = 'Description must be under 2000 characters';
        }

        $today = strtotime(date('Y-m-d'));
        $openDate = $openDatetime !== null ? strtotime(substr($openDatetime, 0, 10)) : false;
        $closeDate = $closeDatetime !== null ? strtotime(substr($closeDatetime, 0, 10)) : false;

        if ($openDatetime === null) {
            $errors[] = 'Opening date is required';
        } elseif (! $allowPastDates && $openDate !== false && $openDate < $today) {
            $errors[] = 'Opening date cannot be in the past';
        }

        if ($closeDatetime === null) {
            $errors[] = 'Closing date is required';
        } elseif (! $allowPastDates && $closeDate !== false && $closeDate < $today) {
            $errors[] = 'Closing date cannot be in the past';
        }

        if ($openDatetime !== null && $closeDatetime !== null && strtotime($closeDatetime) < strtotime($openDatetime)) {
            $errors[] = 'Closing date must be after opening date';
        }

        $errors = array_merge($errors, $this->validateCategoriesErrors($categories));

        return $errors;
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return list<string>
     */
    private function validateCategoriesErrors(array $categories): array
    {
        $errors = [];
        $totalQuestions = 0;

        if ($categories === []) {
            return ['At least one question is required'];
        }

        foreach ($categories as $categoryIndex => $category) {
            $categoryName = trim((string) ($category['name'] ?? ''));
            $displayName = $categoryName !== '' ? $categoryName : 'Category ' . ($categoryIndex + 1);

            if ($categoryName === '') {
                $errors[] = sprintf('Category %d: name is required', $categoryIndex + 1);
            }

            $questions = is_array($category['questions'] ?? null) ? $category['questions'] : [];
            foreach ($questions as $questionIndex => $question) {
                $totalQuestions++;
                $label = sprintf('Category "%s", Q%d', $displayName, $questionIndex + 1);
                $questionText = trim((string) ($question['text'] ?? ''));
                $questionType = trim((string) ($question['type'] ?? ''));
                $options = is_array($question['options'] ?? null) ? $question['options'] : [];

                if ($questionText === '') {
                    $errors[] = sprintf('%s: question text is required', $label);
                } elseif (strlen($questionText) > 500) {
                    $errors[] = sprintf('%s: question too long (max 500 chars)', $label);
                }

                if ($questionType === '') {
                    $errors[] = sprintf('%s: question type is required', $label);
                } elseif (! in_array($questionType, ['text', 'multiple_choice', 'checkbox', 'rating', 'image'], true)) {
                    $errors[] = sprintf('%s: question type is invalid', $label);
                }

                if (in_array($questionType, ['multiple_choice', 'checkbox'], true)) {
                    if (count($options) < 2) {
                        $errors[] = sprintf('%s: %s needs at least 2 options', $label, $questionType === 'checkbox' ? 'checkboxes' : 'multiple choice');
                    }
                    foreach ($options as $optionIndex => $option) {
                        $optionText = trim((string) $option);
                        if ($optionText === '') {
                            $errors[] = sprintf('%s, Option %d: cannot be empty', $label, $optionIndex + 1);
                        } elseif (strlen($optionText) > 200) {
                            $errors[] = sprintf('%s, Option %d: too long (max 200 chars)', $label, $optionIndex + 1);
                        }
                    }
                }
            }
        }

        if ($totalQuestions === 0) {
            $errors[] = 'At least one question is required';
        }

        return $errors;
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     */
    private function validateCategories(array $categories): ?string
    {
        $errors = $this->validateCategoriesErrors($categories);

        return $errors === [] ? null : $errors[0];
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     */
    private function syncSurveyStructure(int $surveyId, array $categories): void
    {
        $existingCategories = $this->categoryModel->where('survey_id', $surveyId)->findAll();
        $existingCategoriesById = [];
        foreach ($existingCategories as $category) {
            $existingCategoriesById[(int) $category['id']] = $category;
        }

        $existingCategoryIds = array_keys($existingCategoriesById);
        $existingQuestions = $existingCategoryIds === []
            ? []
            : $this->questionModel->whereIn('category_id', $existingCategoryIds)->findAll();
        $existingQuestionsById = [];
        foreach ($existingQuestions as $question) {
            $existingQuestionsById[(int) $question['id']] = $question;
        }

        $keptCategoryIds = [];
        $keptQuestionIds = [];
        $categoryMap = [];
        $categoryMap = [];
        $categoryIndexMap = [];
        $categoryNameMap = [];

        // First pass: create/update categories and build the ID mapping map
        foreach (array_values($categories) as $categoryIndex => $category) {
            $incomingCategoryId = isset($category['id']) && $category['id'] !== null ? (string) $category['id'] : null;
            $catName = trim((string) ($category['name'] ?? ''));
            $categoryPayload = [
                'survey_id' => $surveyId,
                'category_name' => $catName !== '' ? $catName : 'Category ' . ($categoryIndex + 1),
                'description' => trim((string) ($category['description'] ?? '')),
                'order_number' => $categoryIndex + 1,
            ];

            if ($incomingCategoryId !== null && is_numeric($incomingCategoryId) && (int) $incomingCategoryId > 0 && isset($existingCategoriesById[(int) $incomingCategoryId])) {
                $this->categoryModel->update((int) $incomingCategoryId, $categoryPayload);
                $categoryId = (int) $incomingCategoryId;
            } else {
                $this->categoryModel->insert($categoryPayload);
                $categoryId = (int) $this->categoryModel->getInsertID();
            }

            $keptCategoryIds[] = $categoryId;
            if ($incomingCategoryId !== null && $incomingCategoryId !== '') {
                $categoryMap[$incomingCategoryId] = $categoryId;
            }
            $categoryIndexMap[$categoryIndex] = $categoryId;
            $categoryIndexMap[(string) $categoryIndex] = $categoryId;
            $categoryMap['cat_' . ($categoryIndex + 1)] = $categoryId;
            $categoryNameMap[strtolower($catName)] = $categoryId;
        }

        // Second pass: save questions and their dependencies (choices, logic, rating scales)
        foreach (array_values($categories) as $categoryIndex => $category) {
            $incomingCategoryId = isset($category['id']) && $category['id'] !== null ? (string) $category['id'] : null;
            $categoryId = $categoryIndexMap[$categoryIndex] ?? ($incomingCategoryId !== null ? ($categoryMap[$incomingCategoryId] ?? 0) : 0);
            if ($categoryId <= 0) {
                continue;
            }

            $questions = is_array($category['questions'] ?? null) ? $category['questions'] : [];
            foreach ($questions as $question) {
                $incomingQuestionId = isset($question['id']) && $question['id'] !== null ? (int) $question['id'] : 0;
                $qTextSync = trim((string) ($question['text'] ?? ''));
                $resolvedSyncKey = isset($question['analyticsKey']) && trim((string) $question['analyticsKey']) !== ''
                    ? substr(trim((string) $question['analyticsKey']), 0, 64)
                    : (isset($question['analytics_key']) && trim((string) $question['analytics_key']) !== ''
                        ? substr(trim((string) $question['analytics_key']), 0, 64)
                        : \App\Services\AnalyticsService::inferPreMadeAnalyticsKey($qTextSync));
                $questionPayload = [
                    'category_id' => $categoryId,
                    'question_text' => $qTextSync,
                    'question_type' => trim((string) ($question['type'] ?? '')),
                    'required' => filter_var($question['required'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'analytics_key' => $resolvedSyncKey,
                    'rating_min' => isset($question['ratingMin']) ? (int) $question['ratingMin'] : (isset($question['rating_min']) ? (int) $question['rating_min'] : null),
                    'rating_max' => isset($question['ratingMax']) ? (int) $question['ratingMax'] : (isset($question['rating_max']) ? (int) $question['rating_max'] : null),
                    'rating_min_label' => isset($question['ratingMinLabel']) ? trim((string) $question['ratingMinLabel']) : null,
                    'rating_max_label' => isset($question['ratingMaxLabel']) ? trim((string) $question['ratingMaxLabel']) : null,
                ];

                if ($incomingQuestionId > 0 && isset($existingQuestionsById[$incomingQuestionId])) {
                    $this->questionModel->update($incomingQuestionId, $questionPayload);
                    $questionId = $incomingQuestionId;
                } else {
                    $this->questionModel->insert($questionPayload);
                    $questionId = (int) $this->questionModel->getInsertID();
                }

                $keptQuestionIds[] = $questionId;

                // Sync Choices (preserve existing choice IDs where possible so existing answers are not orphaned)
                $existingChoices = $this->choiceModel->where('question_id', $questionId)->orderBy('id', 'ASC')->findAll();
                $normalizedOptions = in_array($questionPayload['question_type'], ['multiple_choice', 'checkbox'], true)
                    ? $this->normalizeQuestionOptions($question['options'] ?? [])
                    : [];
                $insertedChoiceIds = [];
                foreach ($normalizedOptions as $optIndex => $option) {
                    if (isset($existingChoices[$optIndex])) {
                        $existingChoiceId = (int) $existingChoices[$optIndex]['id'];
                        if ((string) ($existingChoices[$optIndex]['choice_text'] ?? '') !== $option) {
                            $this->choiceModel->update($existingChoiceId, [
                                'choice_text' => $option,
                            ]);
                        }
                        $insertedChoiceIds[] = $existingChoiceId;
                    } else {
                        $this->choiceModel->insert([
                            'question_id' => $questionId,
                            'choice_text' => $option,
                        ]);
                        $insertedChoiceIds[] = (int) $this->choiceModel->getInsertID();
                    }
                }
                if (count($existingChoices) > count($normalizedOptions)) {
                    $extraChoiceIds = array_map(
                        static fn (array $c): int => (int) $c['id'],
                        array_slice($existingChoices, count($normalizedOptions))
                    );
                    if ($extraChoiceIds !== []) {
                        $this->choiceModel->whereIn('id', $extraChoiceIds)->delete();
                    }
                }

                // Sync Logic Rules
                $this->db->table('question_logic')->where('question_id', $questionId)->delete();
                if ($questionPayload['question_type'] === 'multiple_choice' 
                    && isset($question['logic']['enabled']) 
                    && $question['logic']['enabled'] === true
                    && is_array($question['logic']['rules'] ?? null)) {

                    foreach ($question['logic']['rules'] as $rule) {
                        $optIndex = isset($rule['optionIndex']) ? (int) $rule['optionIndex'] : -1;
                        if (isset($insertedChoiceIds[$optIndex])) {
                            $choiceId = $insertedChoiceIds[$optIndex];
                            $action = trim((string) ($rule['action'] ?? 'next_section'));
                            if (! in_array($action, ['next_section', 'go_to_section', 'submit'], true)) {
                                $action = 'next_section';
                            }
                            $targetCatId = null;
                            if ($action === 'go_to_section') {
                                $incomingTargetCatId = isset($rule['targetCatId']) && $rule['targetCatId'] !== null ? (string) $rule['targetCatId'] : '';
                                $targetCatIndex = isset($rule['targetCatIndex']) && is_numeric($rule['targetCatIndex']) ? (int) $rule['targetCatIndex'] : -1;

                                if ($incomingTargetCatId !== '' && isset($categoryMap[$incomingTargetCatId])) {
                                    $targetCatId = $categoryMap[$incomingTargetCatId];
                                } elseif ($targetCatIndex >= 0 && isset($categoryIndexMap[$targetCatIndex])) {
                                    $targetCatId = $categoryIndexMap[$targetCatIndex];
                                } elseif (is_numeric($incomingTargetCatId) && (int) $incomingTargetCatId > 0 && in_array((int) $incomingTargetCatId, $keptCategoryIds, true)) {
                                    $targetCatId = (int) $incomingTargetCatId;
                                } elseif (preg_match('/^cat_(\d+)$/', $incomingTargetCatId, $matches)) {
                                    $numericIdx = ((int) $matches[1]) - 1;
                                    if (isset($categoryIndexMap[$numericIdx])) {
                                        $targetCatId = $categoryIndexMap[$numericIdx];
                                    }
                                }
                            }

                            $this->db->table('question_logic')->insert([
                                'question_id' => $questionId,
                                'choice_id' => $choiceId,
                                'action' => $action,
                                'target_category_id' => $targetCatId,
                            ]);
                        }
                    }
                }
            }
        }

        $removedQuestionIds = array_values(array_diff(array_keys($existingQuestionsById), $keptQuestionIds));
        if ($removedQuestionIds !== []) {
            $this->deleteSurveyAnswerImagesForQuestionIds($removedQuestionIds);
            $this->db->table('answers')->whereIn('question_id', $removedQuestionIds)->delete();
            $this->choiceModel->whereIn('question_id', $removedQuestionIds)->delete();
            $this->db->table('question_logic')->whereIn('question_id', $removedQuestionIds)->delete();
            $this->questionModel->whereIn('id', $removedQuestionIds)->delete();
        }

        $removedCategoryIds = array_values(array_diff(array_keys($existingCategoriesById), $keptCategoryIds));
        if ($removedCategoryIds !== []) {
            $this->categoryModel->whereIn('id', $removedCategoryIds)->delete();
        }
    }

    private function deleteSurveyStructure(int $surveyId): void
    {
        $categories = $this->categoryModel->where('survey_id', $surveyId)->findAll();
        $categoryIds = array_map(static fn (array $category): int => (int) $category['id'], $categories);
        if ($categoryIds !== []) {
            $questions = $this->questionModel->whereIn('category_id', $categoryIds)->findAll();
            $questionIds = array_map(static fn (array $question): int => (int) $question['id'], $questions);
            if ($questionIds !== []) {
                $this->deleteSurveyAnswerImagesForQuestionIds($questionIds);
                $this->db->table('answers')->whereIn('question_id', $questionIds)->delete();
                $this->choiceModel->whereIn('question_id', $questionIds)->delete();
                $this->db->table('question_logic')->whereIn('question_id', $questionIds)->delete();
                $this->questionModel->whereIn('id', $questionIds)->delete();
            }
            $this->categoryModel->whereIn('id', $categoryIds)->delete();
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getQuestionRecordsForSurvey(int $surveyId): array
    {
        return $this->db->table('questions q')
            ->select('q.*')
            ->join('categories cat', 'cat.id = q.category_id')
            ->where('cat.survey_id', $surveyId)
            ->orderBy('cat.order_number', 'ASC')
            ->orderBy('q.id', 'ASC')
            ->get()
            ->getResultArray();
    }

    private function resolveCategoryForSurvey(int $surveyId, ?int $categoryId = null, string $categoryName = ''): int
    {
        if ($categoryId !== null && $categoryId > 0) {
            $category = $this->categoryModel
                ->where('id', $categoryId)
                ->where('survey_id', $surveyId)
                ->first();

            if (is_array($category)) {
                return (int) $category['id'];
            }
        }

        $categoryName = trim($categoryName);
        if ($categoryName !== '') {
            $existing = $this->categoryModel
                ->where('survey_id', $surveyId)
                ->where('category_name', $categoryName)
                ->first();

            if (is_array($existing)) {
                return (int) $existing['id'];
            }

            $nextOrder = ((int) $this->categoryModel->selectMax('order_number')->where('survey_id', $surveyId)->get()->getRow('order_number')) + 1;
            $this->categoryModel->insert([
                'survey_id' => $surveyId,
                'category_name' => $categoryName,
                'order_number' => max(1, $nextOrder),
            ]);

            return (int) $this->categoryModel->getInsertID();
        }

        $firstCategory = $this->categoryModel
            ->where('survey_id', $surveyId)
            ->orderBy('order_number', 'ASC')
            ->orderBy('id', 'ASC')
            ->first();

        if (is_array($firstCategory)) {
            return (int) $firstCategory['id'];
        }

        $this->categoryModel->insert([
            'survey_id' => $surveyId,
            'category_name' => 'General',
            'order_number' => 1,
        ]);

        return (int) $this->categoryModel->getInsertID();
    }

    private function validateSurveyAnswerImage(UploadedFile $file): ?string
    {
        if (! $file->isValid()) {
            return 'One of the uploaded images could not be processed.';
        }

        $mimeType = strtolower((string) $file->getMimeType());
        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return 'Survey image answers must be JPG, PNG, WEBP, or GIF files.';
        }

        if (($file->getSize() ?? 0) > 5 * 1024 * 1024) {
            return 'Survey image answers must be 5 MB or smaller.';
        }

        return null;
    }

    private function storeSurveyAnswerImage(UploadedFile $file, int $surveyId, int $questionId, ?string $respondentKey = null): string
    {
        $supabaseRef = $this->uploadSurveyAnswerImageToSupabase($file, $surveyId, $questionId, $respondentKey);
        if ($supabaseRef !== null) {
            return $supabaseRef;
        }

        $directory = $this->getSurveyAnswerUploadDirectory();
        if (! is_dir($directory)) {
            mkdir($directory, 0750, true);
        }

        $extension = $file->getExtension() ?: $file->guessExtension() ?: 'bin';
        $safeRespondent = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string) ($respondentKey ?? 'guest'));
        $filename = sprintf(
            'survey_%d_question_%d_%s_%s.%s',
            $surveyId,
            $questionId,
            trim((string) $safeRespondent, '_') ?: 'guest',
            bin2hex(random_bytes(6)),
            strtolower($extension)
        );

        $file->move($directory, $filename, true);

        return 'survey_answers/' . $filename;
    }

    private function getSurveyAnswerUploadDirectory(): string
    {
        return rtrim(WRITEPATH, '\\/') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'survey_answers';
    }

    private function resolveSurveyAnswerImagePath(string $relativePath): string
    {
        $storage = new \App\Services\SupabaseStorageService();
        $safe = $storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $relativePath);
        return $safe ?? '';
    }

    private function deleteSurveyAnswerImage(?string $relativePath): void
    {
        $path = trim((string) $relativePath);
        if ($path === '') {
            return;
        }

        $storage = new \App\Services\SupabaseStorageService();
        if ($storage->isSupabaseReference($path)) {
            $storage->deleteReference($path);
            return;
        }

        $absolutePath = $storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $path);
        if ($absolutePath !== null && is_file($absolutePath)) {
            @unlink($absolutePath);
        }
    }

    /**
     * @param array<int, int> $questionIds
     */
    private function deleteSurveyAnswerImagesForQuestionIds(array $questionIds): void
    {
        if ($questionIds === []) {
            return;
        }

        $answers = $this->answerModel
            ->select('answer_image_path')
            ->whereIn('question_id', $questionIds)
            ->findAll();

        foreach ($answers as $answer) {
            $this->deleteSurveyAnswerImage($answer['answer_image_path'] ?? null);
        }
    }

    private function getSurveyAnswerImageUrl(int $answerId, ?string $knownImagePath = null): string
    {
        // Never expose raw public Supabase Storage URLs for private survey attachments;
        // always serve through the authenticated & scope-checked PHP endpoint.
        return base_url('surveys/answers/' . $answerId . '/image');
    }

    private function uploadSurveyAnswerImageToSupabase(UploadedFile $file, int $surveyId, int $questionId, ?string $respondentKey = null): ?string
    {
        $storage = new \App\Services\SupabaseStorageService();
        if (! $storage->isConfigured()) {
            return null;
        }

        $extension = strtolower($file->getExtension() ?: $file->guessExtension() ?: 'bin');
        $safeRespondent = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string) ($respondentKey ?? 'guest'));
        $filename = sprintf(
            'survey_%d_question_%d_%s_%s.%s',
            $surveyId,
            $questionId,
            trim((string) $safeRespondent, '_') ?: 'guest',
            bin2hex(random_bytes(6)),
            $extension
        );
        $objectPath = sprintf('survey_answers/%d/%d/%s', $surveyId, $questionId, $filename);

        return $storage->uploadUploadedFile($file, $objectPath, false, true);
    }
}
