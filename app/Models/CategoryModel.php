<?php

namespace App\Models;

use CodeIgniter\Model;

class CategoryModel extends Model
{
    protected $table = 'categories';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'survey_id',
        'category_name',
        'description',
        'order_number',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('category_name', $data['data']) && is_string($data['data']['category_name']) && trim($data['data']['category_name']) !== '') {
            $data['data']['category_name'] = \App\Services\TextStandardizer::toTitleCase($data['data']['category_name'], true);
        }
        if (array_key_exists('description', $data['data']) && is_string($data['data']['description']) && trim($data['data']['description']) !== '') {
            $data['data']['description'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['description']);
        }

        return $data;
    }
}
