<?php

namespace App\Models;

use CodeIgniter\Model;

class SurveyModel extends Model
{
    protected $table = 'surveys';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'title',
        'description',
        'campus_id',
        'status',
        'allow_multiple_responses',
        'current_batch',
        'open_datetime',
        'close_datetime',
        'survey_state',
        'scheduled_for',
        'inactivity_processed_at',
    ];

    protected $beforeInsert = ['standardizeFields', 'castBooleans'];
    protected $beforeUpdate = ['standardizeFields', 'castBooleans'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('title', $data['data']) && is_string($data['data']['title']) && trim($data['data']['title']) !== '') {
            $data['data']['title'] = \App\Services\TextStandardizer::toTitleCase($data['data']['title'], true);
        }
        if (array_key_exists('description', $data['data']) && is_string($data['data']['description']) && trim($data['data']['description']) !== '') {
            $data['data']['description'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['description']);
        }

        return $data;
    }

    /**
     * PostgreSQL boolean columns strictly require boolean types, not integers (0 or 1).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function castBooleans(array $data): array
    {
        if (isset($data['data']) && array_key_exists('allow_multiple_responses', $data['data'])) {
            $data['data']['allow_multiple_responses'] = filter_var($data['data']['allow_multiple_responses'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }
}
