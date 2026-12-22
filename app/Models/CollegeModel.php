<?php

namespace App\Models;

use CodeIgniter\Model;

class CollegeModel extends Model
{
    protected $table = 'colleges';
    protected $primaryKey = 'College_ID';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $allowedFields = [
        'Campus_ID',
        'College_Name',
        'Abbreviation',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('College_Name', $data['data']) && is_string($data['data']['College_Name']) && trim($data['data']['College_Name']) !== '') {
            $data['data']['College_Name'] = \App\Services\TextStandardizer::toTitleCase($data['data']['College_Name'], true);
        }
        if (array_key_exists('Abbreviation', $data['data']) && is_string($data['data']['Abbreviation']) && trim($data['data']['Abbreviation']) !== '') {
            $data['data']['Abbreviation'] = \App\Services\TextStandardizer::toUppercaseCode($data['data']['Abbreviation']);
        }

        return $data;
    }

    public function findById(int $id): ?array
    {
        $college = $this->where('College_ID', $id)->first();
        return is_array($college) ? $college : null;
    }

    public function findByCampusId(int $campusId): array
    {
        return $this->where('Campus_ID', $campusId)
            ->orderBy('College_Name', 'ASC')
            ->findAll();
    }
}
