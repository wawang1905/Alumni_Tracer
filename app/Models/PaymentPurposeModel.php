<?php

namespace App\Models;

use CodeIgniter\Model;

class PaymentPurposeModel extends Model
{
    protected $DBGroup          = 'default';
    protected $table            = 'payment_purposes';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'code',
        'name',
        'description',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Get all active payment purposes (auto-seeding defaults if the table is empty).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActivePurposes(): array
    {
        $rows = $this->where('is_active', true)
            ->orderBy('id', 'ASC')
            ->findAll();

        if ($rows === []) {
            $this->seedDefaultPurposesIfEmpty();
            $rows = $this->where('is_active', true)
                ->orderBy('id', 'ASC')
                ->findAll();
        }

        return $rows;
    }

    /**
     * Idempotently seed standard alumni payment purposes when the table has no rows.
     */
    public function seedDefaultPurposesIfEmpty(): void
    {
        try {
            if ($this->countAllResults() > 0) {
                return;
            }

            $defaults = [
                ['code' => 'alumni_id',      'name' => 'Alumni ID Fee',               'description' => 'Official USTP Alumni Identification Card fee.',     'is_active' => true],
                ['code' => 'membership',     'name' => 'Membership Fee',              'description' => 'Alumni Association membership dues.',              'is_active' => true],
                ['code' => 'event_fee',      'name' => 'Event Fee',                   'description' => 'Registration fee for alumni homecoming or events.', 'is_active' => true],
                ['code' => 'graduation_fee', 'name' => 'Graduation Fee',              'description' => 'Graduation-related alumni fee.',                   'is_active' => true],
                ['code' => 'document_cert',  'name' => 'Document or Certificate Fee', 'description' => 'Fee for alumni certifications and documents.',      'is_active' => true],
                ['code' => 'donation',       'name' => 'Donation',                    'description' => 'Voluntary alumni contribution or scholarship fund.', 'is_active' => true],
                ['code' => 'other',          'name' => 'Other',                       'description' => 'Other miscellaneous alumni payments.',             'is_active' => true],
            ];

            foreach ($defaults as $row) {
                $this->insert($row);
            }
        } catch (\Throwable) {
            // Non-blocking
        }
    }

    /**
     * Find an active payment purpose by its primary key ID.
     */
    public function findActiveById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        return $this->where('id', $id)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Find a payment purpose by its unique code.
     */
    public function findByCode(string $code): ?array
    {
        $cleanCode = strtolower(trim($code));
        if ($cleanCode === '') {
            return null;
        }

        return $this->where('code', $cleanCode)->first();
    }

    /**
     * Find an active payment purpose by its unique code.
     */
    public function findActiveByCode(string $code): ?array
    {
        $cleanCode = strtolower(trim($code));
        if ($cleanCode === '') {
            return null;
        }

        return $this->where('code', $cleanCode)
            ->where('is_active', true)
            ->first();
    }
}
