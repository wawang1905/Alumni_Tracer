<?php

namespace App\Controllers;

use App\Models\Activity_Model;
use App\Models\NewsModel;
use App\Services\SupabaseStorageService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\ResponseInterface;

class NewsController extends BaseController
{
    public const MAX_IMAGES = 10;
    public const MAX_IMAGE_BYTES = 5_242_880; // 5 MB per image

    private NewsModel $newsModel;
    private SupabaseStorageService $storage;

    public function __construct()
    {
        helper(['filesystem', 'text']);
        $this->newsModel = new NewsModel();
        $this->storage = new SupabaseStorageService();
    }

    public function list(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $items = array_map(fn (array $item): array => $this->formatNewsItem($item), $this->newsModel->getAllPublished());

        return $this->response->setJSON([
            'success' => true,
            'news' => $items,
        ]);
    }

    public function create(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            Activity_Model::recordSecurity(
                'Blocked News Publication',
                'news',
                'Denied unauthorized attempt to publish a news post.',
                ['status' => 'blocked', 'http_status' => 401],
                $this->request
            );
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $title = trim((string) $this->request->getPost('title'));
        $content = trim((string) $this->request->getPost('content'));

        if ($title === '' || $content === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please add both a title and content.',
            ]);
        }

        $linkUrl = trim((string) $this->request->getPost('link_url'));
        if ($linkUrl !== '' && ! $this->isSafeHttpUrl($linkUrl)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid http:// or https:// link URL.',
            ]);
        }

        $uploadedFiles = $this->collectUploadedImages();
        if (count($uploadedFiles) > self::MAX_IMAGES) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'You can upload a maximum of ' . self::MAX_IMAGES . ' pictures per news post.',
            ]);
        }

        $storedPaths = [];
        foreach ($uploadedFiles as $file) {
            $stored = $this->storeUploadedImage($file);
            if (($stored['ok'] ?? false) !== true) {
                // Roll back any already-uploaded files for this failed post
                foreach ($storedPaths as $p) {
                    $this->deleteStoredImage($p);
                }
                return $this->response->setStatusCode((int) ($stored['status'] ?? 422))->setJSON([
                    'success' => false,
                    'message' => (string) ($stored['message'] ?? 'Unable to upload image.'),
                ]);
            }
            $storedPaths[] = (string) $stored['path'];
        }

        $user = session('auth_user');
        $authorName = trim((string) (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
        if ($authorName === '') {
            $authorName = (string) ($user['name'] ?? 'Staff Office');
        }

        $payload = [
            'title' => $title,
            'content' => $content,
            'link_url' => $linkUrl !== '' ? $linkUrl : null,
            'image_path' => $storedPaths[0] ?? null,
            'image_paths' => $storedPaths !== [] ? json_encode($storedPaths, JSON_UNESCAPED_SLASHES) : null,
            'author_name' => $authorName,
            'author_role' => (string) ($user['role'] ?? 'staff'),
        ];

        $this->newsModel->insert($payload);
        $id = (int) $this->newsModel->getInsertID();
        $savedPost = $this->newsModel->find($id);
        if (! is_array($savedPost)) {
            $savedPost = array_merge($payload, [
                'id' => $id,
                'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format(\DateTimeInterface::ATOM),
            ]);
        }

        Activity_Model::record(
            'Published News Post',
            'news',
            sprintf('Published news announcement "%s" (#%d)', $title, $id),
            [
                'affected_record_id' => (string) $id,
                'title'              => $title,
                'image_count'        => count($storedPaths),
                'has_link'           => $linkUrl !== '',
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setStatusCode(201)->setJSON([
            'success' => true,
            'message' => 'News post published successfully.',
            'data' => $this->formatNewsItem($savedPost),
        ]);
    }

    public function update(int $id): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            Activity_Model::recordSecurity(
                'Blocked News Publication',
                'news',
                'Denied unauthorized attempt to publish a news post.',
                ['status' => 'blocked', 'http_status' => 401],
                $this->request
            );
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $post = $this->newsModel->find($id);
        if (! $post) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'News post not found.',
            ]);
        }

        $title = trim((string) $this->request->getPost('title'));
        $content = trim((string) $this->request->getPost('content'));
        $linkUrl = trim((string) $this->request->getPost('link_url'));
        $removeImage = strtolower(trim((string) $this->request->getPost('remove_image'))) === '1';

        if ($title === '' || $content === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please add both a title and content.',
            ]);
        }

        if ($linkUrl !== '' && ! $this->isSafeHttpUrl($linkUrl)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid http:// or https:// link URL.',
            ]);
        }

        $existingPaths = NewsModel::extractImagePaths($post);
        $retainedPaths = $existingPaths;

        // If client explicitly sent retained_images (JSON array of paths to keep), honor it
        $retainedRaw = $this->request->getPost('retained_images');
        if ($removeImage) {
            $retainedPaths = [];
        } elseif ($retainedRaw !== null && $retainedRaw !== '') {
            $decoded = is_array($retainedRaw) ? $retainedRaw : json_decode((string) $retainedRaw, true);
            if (is_array($decoded)) {
                $allowedSet = array_flip($existingPaths);
                $retainedPaths = [];
                foreach ($decoded as $p) {
                    $clean = trim((string) $p);
                    if ($clean !== '' && isset($allowedSet[$clean]) && ! in_array($clean, $retainedPaths, true)) {
                        $retainedPaths[] = $clean;
                    }
                }
            }
        }

        $uploadedFiles = $this->collectUploadedImages();
        if (count($retainedPaths) + count($uploadedFiles) > self::MAX_IMAGES) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'A news post can have at most ' . self::MAX_IMAGES . ' pictures in total.',
            ]);
        }

        $newlyStoredPaths = [];
        foreach ($uploadedFiles as $file) {
            $stored = $this->storeUploadedImage($file);
            if (($stored['ok'] ?? false) !== true) {
                foreach ($newlyStoredPaths as $p) {
                    $this->deleteStoredImage($p);
                }
                return $this->response->setStatusCode((int) ($stored['status'] ?? 422))->setJSON([
                    'success' => false,
                    'message' => (string) ($stored['message'] ?? 'Unable to upload image.'),
                ]);
            }
            $newlyStoredPaths[] = (string) $stored['path'];
        }

        $finalPaths = array_values(array_merge($retainedPaths, $newlyStoredPaths));

        // Delete any existing images that were removed during edit
        foreach ($existingPaths as $oldPath) {
            if (! in_array($oldPath, $finalPaths, true)) {
                $this->deleteStoredImage($oldPath);
            }
        }

        $this->newsModel->update($id, [
            'title' => $title,
            'content' => $content,
            'link_url' => $linkUrl !== '' ? $linkUrl : null,
            'image_path' => $finalPaths[0] ?? null,
            'image_paths' => $finalPaths !== [] ? json_encode($finalPaths, JSON_UNESCAPED_SLASHES) : null,
        ]);

        $updated = $this->newsModel->find($id);

        $diff = Activity_Model::buildDiff(
            [
                'title'       => (string) ($post['title'] ?? ''),
                'link_url'    => (string) ($post['link_url'] ?? ''),
                'image_count' => count($existingPaths),
            ],
            [
                'title'       => $title,
                'link_url'    => $linkUrl,
                'image_count' => count($finalPaths),
            ],
            ['title', 'link_url', 'image_count']
        );
        Activity_Model::record(
            'Updated News Post',
            'news',
            sprintf('Updated news announcement "%s" (#%d)', $title, $id),
            [
                'affected_record_id' => (string) $id,
                'before'             => $diff['before'],
                'after'              => $diff['after'],
                'changed_fields'     => $diff['changed_fields'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'News post updated successfully.',
            'data' => $this->formatNewsItem(is_array($updated) ? $updated : $post),
        ]);
    }

    public function delete(int $id): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            Activity_Model::recordSecurity(
                'Blocked News Publication',
                'news',
                'Denied unauthorized attempt to publish a news post.',
                ['status' => 'blocked', 'http_status' => 401],
                $this->request
            );
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $post = $this->newsModel->find($id);
        if (! $post) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'News post not found.',
            ]);
        }

        foreach (NewsModel::extractImagePaths($post) as $storedPath) {
            $this->deleteStoredImage($storedPath);
        }

        $this->newsModel->delete($id);

        Activity_Model::record(
            'Deleted News Post',
            'news',
            sprintf('Deleted news announcement "%s" (#%d)', (string) ($post['title'] ?? 'Untitled'), $id),
            [
                'affected_record_id' => (string) $id,
                'before'             => [
                    'title'       => (string) ($post['title'] ?? ''),
                    'author_name' => (string) ($post['author_name'] ?? ''),
                ],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'News post deleted successfully.',
        ]);
    }

    /**
     * Format a news_posts row with both legacy `image_url` and multi-image `image_urls` / `image_paths`.
     *
     * @return array<string, mixed>
     */
    private function formatNewsItem(array $item): array
    {
        $paths = NewsModel::extractImagePaths($item);
        $urls = [];
        $validPaths = [];

        foreach ($paths as $p) {
            $resolved = $this->storage->resolvePublicUrl($p);
            if (is_string($resolved) && $resolved !== '') {
                $urls[] = $resolved;
                $validPaths[] = $p;
            }
        }

        $rawLinkUrl = trim((string) ($item['link_url'] ?? ''));
        $safeLinkUrl = ($rawLinkUrl !== '' && $this->isSafeHttpUrl($rawLinkUrl)) ? $rawLinkUrl : '';

        return [
            'id' => (int) ($item['id'] ?? 0),
            'title' => (string) ($item['title'] ?? ''),
            'content' => (string) ($item['content'] ?? ''),
            'link_url' => $safeLinkUrl,
            'image_url' => $urls[0] ?? null,
            'image_urls' => $urls,
            'image_paths' => $validPaths,
            'author' => (string) ($item['author_name'] ?? 'Staff Office'),
            'author_role' => (string) ($item['author_role'] ?? 'Staff'),
            'created_at' => (string) ($item['created_at'] ?? ''),
        ];
    }

    /**
     * Collect all uploaded image files from `images[]` (preferred) or legacy `image`.
     *
     * @return array<int, UploadedFile>
     */
    private function collectUploadedImages(): array
    {
        $collected = [];
        $allFiles = $this->request->getFiles();

        $multi = $allFiles['images'] ?? null;
        if (is_array($multi)) {
            foreach ($multi as $file) {
                if ($file instanceof UploadedFile && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                    $collected[] = $file;
                }
            }
        } elseif ($multi instanceof UploadedFile && $multi->getError() !== UPLOAD_ERR_NO_FILE) {
            $collected[] = $multi;
        }

        if ($collected === []) {
            $single = $this->request->getFile('image');
            if ($single instanceof UploadedFile && $single->getError() !== UPLOAD_ERR_NO_FILE) {
                $collected[] = $single;
            }
        }

        return $collected;
    }

    /**
     * Validate and persist one uploaded news image to Supabase Storage (or local fallback).
     *
     * @return array{ok: bool, path?: string, status?: int, message?: string}
     */
    private function storeUploadedImage(UploadedFile $image): array
    {
        if (! $image->isValid()) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Image upload failed: ' . $image->getErrorString(),
            ];
        }

        if ($image->getSize() > self::MAX_IMAGE_BYTES) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Each image must be 5 MB or smaller.',
            ];
        }

        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (! in_array($image->getMimeType(), $allowedMimeTypes, true)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Only JPG, PNG, WEBP, and GIF images are allowed.',
            ];
        }

        $tmpPath = $image->getTempName();
        $imgInfo = ($tmpPath !== '' && is_file($tmpPath)) ? @getimagesize($tmpPath) : false;
        if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Uploaded file is not a valid image.',
            ];
        }

        $newName = $image->getRandomName();
        if ($this->storage->isConfigured()) {
            $uploadedRef = $this->storage->uploadUploadedFile($image, 'news/' . $newName);
            if ($uploadedRef === null) {
                return [
                    'ok' => false,
                    'status' => 500,
                    'message' => 'Unable to upload image to Supabase Storage. Please check storage settings and try again.',
                ];
            }
            return ['ok' => true, 'path' => $uploadedRef];
        }

        $uploadDirectory = ROOTPATH . 'public/uploads/news';
        if (! is_dir($uploadDirectory) && ! @mkdir($uploadDirectory, 0775, true)) {
            log_message('error', 'News image upload failed: unable to create directory {dir}', ['dir' => $uploadDirectory]);
            return [
                'ok' => false,
                'status' => 500,
                'message' => 'Server upload folder is not writable. Please contact the administrator.',
            ];
        }

        try {
            $image->move($uploadDirectory, $newName);
            return ['ok' => true, 'path' => 'uploads/news/' . $newName];
        } catch (\Throwable $e) {
            log_message('error', 'News image move failed: {msg}', ['msg' => $e->getMessage()]);
            return [
                'ok' => false,
                'status' => 500,
                'message' => 'Unable to save the uploaded image. Please try again.',
            ];
        }
    }

    private function deleteStoredImage(string $storedPath): void
    {
        $clean = trim($storedPath);
        if ($clean === '') {
            return;
        }
        if ($this->storage->isSupabaseReference($clean)) {
            $this->storage->deleteReference($clean);
        } else {
            $safePath = $this->storage->resolveSafeLocalPath(ROOTPATH . 'public/uploads/news', preg_replace('#^uploads/news/#i', '', ltrim(str_replace('\\', '/', $clean), '/')) ?? '');
            if ($safePath !== null && is_file($safePath)) {
                @unlink($safePath);
            }
        }
    }

    private function isSafeHttpUrl(string $url): bool
    {
        if (strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = trim((string) parse_url($url, PHP_URL_HOST));

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    private function isStaffAuthorized(): bool
    {
        if (! session()->has('auth_user')) {
            return false;
        }

        return strtolower((string) (session('auth_user.role') ?? '')) === 'head_admin';
    }
}
