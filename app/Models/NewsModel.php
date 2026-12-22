<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\Database;

class NewsModel extends Model
{
    protected $table = 'news_posts';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'title',
        'content',
        'link_url',
        'image_path',
        'image_paths',
        'author_name',
        'author_role',
    ];
    protected $useTimestamps = false;

    protected $validationRules = [
        'title'       => 'required|min_length[2]|max_length[200]',
        'content'     => 'required|min_length[2]|max_length[10000]',
        'author_name' => 'required|max_length[150]',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('title', $data['data']) && is_string($data['data']['title']) && trim($data['data']['title']) !== '') {
            $data['data']['title'] = \App\Services\TextStandardizer::toTitleCase($data['data']['title'], true);
        }
        if (array_key_exists('content', $data['data']) && is_string($data['data']['content']) && trim($data['data']['content']) !== '') {
            $data['data']['content'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['content']);
        }
        if (array_key_exists('author_name', $data['data']) && is_string($data['data']['author_name']) && trim($data['data']['author_name']) !== '') {
            $data['data']['author_name'] = \App\Services\TextStandardizer::toPersonTitleCase($data['data']['author_name']);
        }

        return $data;
    }

    public function getAllPublished(): array
    {
        return $this->select([
                'id',
                'title',
                'content',
                'link_url',
                'image_path',
                'image_paths',
                'author_name',
                'author_role',
                'created_at',
            ])
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->findAll();
    }

    /**
     * Cursor-based server-side pagination for Alumni Dashboard / News feed.
     * Uses parameterized PostgreSQL tuple comparison (created_at, id) < (cursor_created_at, cursor_id)
     * backed by idx_news_posts_created_at_id_desc for O(1) keyset paging with zero duplicates.
     *
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   has_more: bool,
     *   next_cursor: array{created_at: string, id: int}|null,
     *   total_count: int|null
     * }
     */
    public function getPublishedPage(int $limit = 5, ?string $cursorCreatedAt = null, ?int $cursorId = null): array
    {
        $limit = max(1, min(20, $limit));
        $db = Database::connect();
        $quotedTable = $db->escapeIdentifiers($db->prefixTable($this->table));

        $columns = 'id, title, content, link_url, image_path, image_paths, author_name, author_role, created_at';
        $hasCursor = $cursorCreatedAt !== null && trim($cursorCreatedAt) !== '' && $cursorId !== null && $cursorId > 0;

        if ($hasCursor) {
            $sql = "SELECT {$columns}
                    FROM {$quotedTable}
                    WHERE (created_at, id) < (?::timestamp, ?::bigint)
                    ORDER BY created_at DESC, id DESC
                    LIMIT ?";
            $rows = $db->query($sql, [trim($cursorCreatedAt), $cursorId, $limit + 1])->getResultArray();
            $totalCount = null;
        } else {
            $sql = "SELECT {$columns}
                    FROM {$quotedTable}
                    ORDER BY created_at DESC, id DESC
                    LIMIT ?";
            $rows = $db->query($sql, [$limit + 1])->getResultArray();
            $totalCount = (int) $this->countAllResults();
        }

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $nextCursor = null;
        if ($hasMore && $rows !== []) {
            $last = $rows[count($rows) - 1];
            $nextCursor = [
                'created_at' => (string) ($last['created_at'] ?? ''),
                'id'         => (int) ($last['id'] ?? 0),
            ];
        }

        return [
            'items'       => $rows,
            'has_more'    => $hasMore,
            'next_cursor' => $nextCursor,
            'total_count' => $totalCount,
        ];
    }

    /**
     * Extract ordered list of stored image paths from a news_posts row
     * (supports both multi-image JSON `image_paths` and legacy single `image_path`).
     *
     * @return array<int, string>
     */
    public static function extractImagePaths(array $item): array
    {
        $paths = [];
        $rawJson = trim((string) ($item['image_paths'] ?? ''));
        if ($rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            if (is_array($decoded)) {
                foreach ($decoded as $p) {
                    $clean = trim((string) $p);
                    if ($clean !== '' && ! in_array($clean, $paths, true)) {
                        $paths[] = $clean;
                    }
                }
            }
        }

        if ($paths === []) {
            $legacy = trim((string) ($item['image_path'] ?? ''));
            if ($legacy !== '') {
                $paths[] = $legacy;
            }
        }

        return $paths;
    }
}
