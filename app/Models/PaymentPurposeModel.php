<?php

namespace App\Models;

use CodeIgniter\Model;

class PaymentPurposeModel extends Model
{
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
        'default_amount',
        'is_active',
        'created_at',
        'updated_at',
    ];

    /**
     * Valid values for the PostgreSQL `payment_type` enum on `public.payments`.
     */
    public const VALID_PAYMENT_TYPE_ENUMS = [
        'alumni_id',
        'membership',
        'event_fee',
        'graduation_fee',
        'document_cert',
        'donation',
        'other',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('name', $data['data']) && is_string($data['data']['name']) && trim($data['data']['name']) !== '') {
            $data['data']['name'] = \App\Services\TextStandardizer::toTitleCase($data['data']['name'], true);
        }
        if (array_key_exists('description', $data['data']) && is_string($data['data']['description']) && trim($data['data']['description']) !== '') {
            $data['data']['description'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['description']);
        }

        return $data;
    }

    /**
     * Get all active payment purposes (auto-seeding defaults if the table is empty).
     * Ordered with Alumni ID Fee first, custom purposes in the middle, and Other last.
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

        usort($rows, static function (array $a, array $b): int {
            $codeA = strtolower(trim((string) ($a['code'] ?? '')));
            $codeB = strtolower(trim((string) ($b['code'] ?? '')));
            $rankA = $codeA === 'alumni_id' ? 0 : ($codeA === 'other' ? 2 : 1);
            $rankB = $codeB === 'alumni_id' ? 0 : ($codeB === 'other' ? 2 : 1);
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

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
                [
                    'code'           => 'alumni_id',
                    'name'           => 'Alumni ID Fee',
                    'description'    => 'Official USTP Alumni Identification Card fee.',
                    'default_amount' => 250.00,
                    'is_active'      => true,
                ],
                [
                    'code'           => 'other',
                    'name'           => 'Other',
                    'description'    => 'Other custom alumni payments.',
                    'default_amount' => null,
                    'is_active'      => true,
                ],
            ];

            foreach ($defaults as $row) {
                $this->insert($row);
            }
        } catch (\Throwable) {
            // Non-blocking
        }
    }

    /**
     * Map any payment purpose code to a valid PostgreSQL `payment_type` enum value.
     */
    public function resolvePaymentTypeEnum(string $code): string
    {
        $clean = strtolower(trim($code));
        return in_array($clean, self::VALID_PAYMENT_TYPE_ENUMS, true) ? $clean : 'other';
    }

    /**
     * Find an existing purpose by case-insensitive name (re-activating and updating its
     * default amount) or create a new active custom payment purpose with its default amount.
     */
    public function findOrCreateCustomPurpose(string $rawName, float $defaultAmount): ?array
    {
        $cleanName = trim((string) preg_replace('/\s+/', ' ', $rawName));
        if ($cleanName === '') {
            return null;
        }
        $cleanName = mb_substr($cleanName, 0, 100);
        $amountVal = round($defaultAmount, 2);

        // Check if a purpose with this exact name already exists (active or inactive)
        $existing = $this->where('LOWER(TRIM(name))', strtolower($cleanName))->first();
        if (is_array($existing) && ! empty($existing['id'])) {
            $updateData = [
                'is_active'      => true,
                'default_amount' => $amountVal,
            ];
            $this->update((int) $existing['id'], $updateData);
            return $this->find((int) $existing['id']);
        }

        // Generate a unique code slug for the new custom purpose
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $cleanName));
        $slug = trim($slug, '_');
        if ($slug === '') {
            $slug = 'purpose';
        }
        $baseCode = 'custom_' . substr($slug, 0, 40);
        $code = $baseCode;
        $suffix = 2;
        while ($this->findByCode($code) !== null) {
            $code = substr($baseCode, 0, 44) . '_' . $suffix;
            $suffix++;
        }

        $insertId = $this->insert([
            'code'           => $code,
            'name'           => $cleanName,
            'description'    => 'Custom payment purpose.',
            'default_amount' => $amountVal,
            'is_active'      => true,
        ], true);

        if (! $insertId) {
            return null;
        }

        return $this->find((int) $insertId);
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
