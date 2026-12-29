<?php

namespace App\Models;

use CodeIgniter\Model;

class StaffModel extends Model
{
    protected $table = 'staffs';
    protected $primaryKey = 'Staff_ID';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;

    protected $allowedFields = [
        'Campus_ID',
        'College_ID',
        'Department_ID',
        'First_Name',
        'Middle_Name',
        'Last_Name',
        'Suffix',
        'Email',
        'Contact_Number',
        'Position',
        'Role',
        'Status',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }

        foreach (['First_Name', 'Middle_Name', 'Last_Name'] as $nameField) {
            if (array_key_exists($nameField, $data['data']) && is_string($data['data'][$nameField])) {
                $trimmed = trim($data['data'][$nameField]);
                $data['data'][$nameField] = $trimmed !== ''
                    ? \App\Services\TextStandardizer::toPersonTitleCase($trimmed)
                    : ($nameField === 'Middle_Name' ? null : '');
            }
        }

        if (array_key_exists('Suffix', $data['data']) && is_string($data['data']['Suffix'])) {
            $data['data']['Suffix'] = \App\Services\TextStandardizer::formatSuffix($data['data']['Suffix']);
        }

        if (array_key_exists('Email', $data['data']) && is_string($data['data']['Email'])) {
            $data['data']['Email'] = strtolower(trim($data['data']['Email']));
        }

        if (array_key_exists('Position', $data['data']) && is_string($data['data']['Position']) && trim($data['data']['Position']) !== '') {
            $data['data']['Position'] = \App\Services\TextStandardizer::toTitleCase($data['data']['Position'], true);
        }

        if (array_key_exists('Contact_Number', $data['data']) && is_string($data['data']['Contact_Number'])) {
            $trimmed = trim($data['data']['Contact_Number']);
            $data['data']['Contact_Number'] = $trimmed !== '' ? $trimmed : null;
        }

        return $data;
    }

    public function findByEmail(string $email): ?array
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        $row = $this->where('LOWER("Email")', $normalized)->first();

        return is_array($row) ? $row : null;
    }
}
