<?php

namespace App\Models;

use CodeIgniter\Model;

class DepartmentModel extends Model
{
    protected $table = 'departments';
    protected $primaryKey = 'Department_ID';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $allowedFields = [
        'Campus_ID',
        'College_ID',
        'Department_Name',
        'Abbreviation',
        'Coordinator_Name',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('Department_Name', $data['data']) && is_string($data['data']['Department_Name']) && trim($data['data']['Department_Name']) !== '') {
            $data['data']['Department_Name'] = \App\Services\TextStandardizer::toTitleCase($data['data']['Department_Name'], true);
        }
        if (array_key_exists('Abbreviation', $data['data']) && is_string($data['data']['Abbreviation']) && trim($data['data']['Abbreviation']) !== '') {
            $data['data']['Abbreviation'] = \App\Services\TextStandardizer::toUppercaseCode($data['data']['Abbreviation']);
        }
        if (array_key_exists('Coordinator_Name', $data['data']) && is_string($data['data']['Coordinator_Name']) && trim($data['data']['Coordinator_Name']) !== '') {
            $data['data']['Coordinator_Name'] = \App\Services\TextStandardizer::toPersonTitleCase($data['data']['Coordinator_Name']);
        }

        return $data;
    }

    public function findById(int $id): ?array
    {
        $department = $this->where('Department_ID', $id)->first();
        return is_array($department) ? $department : null;
    }

    public function findByCampusId(int $campusId): array
    {
        return $this->where('Campus_ID', $campusId)
            ->orderBy('Department_Name', 'ASC')
            ->findAll();
    }

    public function findByCollegeId(int $collegeId): array
    {
        return $this->where('College_ID', $collegeId)
            ->orderBy('Department_Name', 'ASC')
            ->findAll();
    }
}
