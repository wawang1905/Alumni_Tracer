<?php

namespace App\Models;

use CodeIgniter\Model;

class CampusModel extends Model
{
    protected $table = 'campuses';
    protected $primaryKey = 'Campus_ID';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $allowedFields = [
        'School_Name',
        'Abbreviation',
        'Campus',
        'Address',
        'Alumni_Head_Email',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        foreach (['School_Name', 'Campus', 'Address'] as $col) {
            if (array_key_exists($col, $data['data']) && is_string($data['data'][$col]) && trim($data['data'][$col]) !== '') {
                $data['data'][$col] = \App\Services\TextStandardizer::toTitleCase($data['data'][$col], true);
            }
        }
        if (array_key_exists('Abbreviation', $data['data']) && is_string($data['data']['Abbreviation']) && trim($data['data']['Abbreviation']) !== '') {
            $data['data']['Abbreviation'] = \App\Services\TextStandardizer::toUppercaseCode($data['data']['Abbreviation']);
        }

        return $data;
    }

    public function findById(int $id): ?array
    {
        $campus = $this->where('Campus_ID', $id)->first();
        return is_array($campus) ? $campus : null;
    }
}
