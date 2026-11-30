<?php

declare(strict_types=1);

namespace app\utils;

use app\database\model\AnnotationModel;
use app\database\model\BookModel;
use app\database\model\ReadingProgressModel;
use nova\framework\json\Json;

/**
 * Readest 文件同步的 JSON wire 格式。
 *
 * 对应 Readest 源码：
 * - src/services/sync/file/wire.ts::RemoteLibraryIndex / RemoteBookConfig
 * - src/types/book.ts::Book / BookConfig / BookNote
 *
 * schemaVersion 固定为 1，字段名与客户端字节兼容。
 */
final class ReadestFormat
{
    public const SCHEMA_VERSION = 1;
    public const ANNOTATION_DEVICE = 'readest';

    /* ------------------------------------------------------------------ */
    /* library.json                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<int,array>|null null = 文件不存在或损坏，不能当成空书架
     */
    public static function parseLibrary(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }
        try {
            $decoded = Json::decode($raw, true);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($decoded) || ($decoded['schemaVersion'] ?? null) !== self::SCHEMA_VERSION
            || !isset($decoded['books']) || !is_array($decoded['books'])) {
            return null;
        }
        return $decoded;
    }

    /** library.json 与 config.json 共用的 metaHash，保证两端一致。 */
    public static function bookMetaHash(BookModel $book): string
    {
        if ($book->metaHash !== '') {
            return $book->metaHash;
        }
        return ReadestLayout::metaHashForBook($book);
    }

    /** BookModel → library.json 的 books[] 条目。device-local 字段一律不写。 */
    public static function libraryEntry(BookModel $book): array
    {
        $hash = ReadestLayout::ensureHash($book);
        $format = ReadestLayout::formatFor($book->filename);
        $title = $book->bookName !== '' ? $book->bookName : basename($book->filename);
        $filename = basename($book->filename);
        $sourceTitle = preg_replace('/\.[^.]+$/', '', $filename) ?: $filename;
        $now = (int)(microtime(true) * 1000);
        $created = $book->addTime > 0 ? $book->addTime : $now;
        $updated = $book->update_at > 0 ? $book->update_at : $now;

        return [
            'hash' => $hash,
            'metaHash' => self::bookMetaHash($book),
            'format' => $format,
            'title' => $title,
            'sourceTitle' => $sourceTitle,
            'originalFilename' => $filename,
            'author' => $book->author,
            'tags' => $book->getTags(),
            'createdAt' => $created,
            'updatedAt' => $updated,
            'metadata' => [
                'title' => $title,
                'author' => $book->author,
                'description' => $book->description,
                'language' => 'zh',
            ],
        ];
    }

    /**
     * library.json books[] 条目 → BookModel。
     * 本系统的 filename 只是本地主键；远端文件按 hash 定位，所以无需伪造远端相对路径。
     */
    public static function bookFromEntry(array $entry, ?BookModel $local = null): BookModel
    {
        $book = $local ?? new BookModel();
        $title = (string)($entry['title'] ?? $entry['sourceTitle'] ?? '');
        $sourceTitle = (string)($entry['sourceTitle'] ?? $title);
        $original = (string)($entry['originalFilename'] ?? '');
        $ext = ReadestLayout::extForFormat((string)($entry['format'] ?? 'EPUB'));
        $filename = $original !== '' ? $original : $sourceTitle . '.' . $ext;
        if ($local === null || $book->filename === '') {
            $book->filename = $filename;
        }
        $book->hash = (string)($entry['hash'] ?? '');
        $metaHash = (string)($entry['metaHash'] ?? '');
        if ($metaHash !== '') {
            $book->metaHash = $metaHash;
        }
        $book->bookName = $title;
        $book->author = (string)($entry['author'] ?? '');
        $metadata = $entry['metadata'] ?? [];
        $book->description = is_array($metadata) ? (string)($metadata['description'] ?? '') : '';
        $tags = $entry['tags'] ?? [];
        if (is_array($tags)) {
            $book->setTags(array_values(array_map('strval', $tags)));
        }
        $created = (int)($entry['createdAt'] ?? 0);
        $book->addTime = $created > 0 ? $created : $book->addTime;
        $book->update_at = (int)($entry['updatedAt'] ?? 0);
        $book->splitCategory2Series();
        return $book;
    }

    /**
     * @param  BookModel[] $books
     * @param  string[]    $uploadedHashes 已确认文件上传到远端的 hash
     */
    public static function buildLibrary(array $books, int $updatedAt, array $uploadedHashes = []): string
    {
        $entries = [];
        foreach ($books as $book) {
            $entries[] = self::libraryEntry($book);
        }
        return Json::encode([
            'schemaVersion' => self::SCHEMA_VERSION,
            'books' => $entries,
            'updatedAt' => $updatedAt > 0 ? $updatedAt : (int)(microtime(true) * 1000),
            'uploadedHashes' => array_values($uploadedHashes),
        ]);
    }

    /** 远端 library.json 里所有 hash，供删除传播使用。 */
    public static function libraryHashes(array $index): array
    {
        $hashes = [];
        foreach ($index['books'] ?? [] as $entry) {
            $hash = (string)($entry['hash'] ?? '');
            if ($hash !== '') {
                $hashes[$hash] = $entry;
            }
        }
        return $hashes;
    }

    /* ------------------------------------------------------------------ */
    /* <hash>/config.json                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string,mixed>|null null = 文件不存在/格式不对
     */
    public static function parseConfig(string $raw): ?array
    {
        if (trim($raw) === '') {
            return null;
        }
        try {
            $decoded = Json::decode($raw, true);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($decoded) || ($decoded['schemaVersion'] ?? null) !== self::SCHEMA_VERSION
            || !is_array($decoded['config'] ?? null)) {
            return null;
        }
        return $decoded;
    }

    /**
     * ReadingProgressModel → config.json 文本（保留 Readest 冻结的 envelope 字段）。
     *
     * $existing 是本端上次读到的 config.json：只回写进度，不能抹掉 Readest 的
     * booknotes、精确定位、referencePageCount 或 TTS 包。
     */
    public static function buildConfig(
        ReadingProgressModel $progress,
        string $hash,
        string $deviceId,
        string $metaHash = '',
        array $existing = []
    ): string {
        $existingConfig = is_array($existing['config'] ?? null) ? $existing['config'] : [];
        $locator = $progress->locator !== ''
            ? $progress->locator
            : (string)($existingConfig['location'] ?? $existingConfig['xpointer'] ?? '');
        $location = '';
        $xpointer = '';
        if (str_starts_with($locator, 'epubcfi(')) {
            $location = $locator;
        } elseif ($locator !== '' && (str_starts_with($locator, '/') || str_starts_with($locator, 'xpointer('))) {
            $xpointer = $locator;
        } elseif ($locator !== '') {
            $location = $locator;
        }

        // Readest 的 progress 是 [当前页, 总页]，本系统只有百分比；保留远端总页数换算，
        // 避免每次回写都把 Readest 的真实页数压成 100。
        $existingProgress = is_array($existingConfig['progress'] ?? null) ? $existingConfig['progress'] : [];
        $total = (int)($existingProgress[1] ?? 100);
        $total = $total > 0 ? $total : 100;
        $percent = max(0.0, min(100.0, $progress->percent));
        $config = [
            'progress' => [(int)round($percent / 100 * $total), $total],
            'updatedAt' => $progress->timestamp,
        ];
        if ($location !== '') {
            $config['location'] = $location;
        }
        if ($xpointer !== '') {
            $config['xpointer'] = $xpointer;
        }

        $booknotes = $existing['booknotes'] ?? [];
        $envelope = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'bookHash' => $hash,
            'config' => $config,
            'booknotes' => is_array($booknotes) ? array_values($booknotes) : [],
            'writerDeviceId' => $deviceId,
            'writerVersion' => ReadestLayout::WRITER_VERSION,
            'updatedAt' => max($progress->timestamp, (int)($existing['updatedAt'] ?? 0)),
        ];
        $metaHash = $metaHash !== '' ? $metaHash : (string)($existing['metaHash'] ?? '');
        if ($metaHash !== '') {
            $envelope['metaHash'] = $metaHash;
        }
        if (isset($existing['referencePageCount']) && is_numeric($existing['referencePageCount'])) {
            $envelope['referencePageCount'] = (int)$existing['referencePageCount'];
        }
        if (isset($existing['ttsPacks']) && is_array($existing['ttsPacks'])) {
            $envelope['ttsPacks'] = $existing['ttsPacks'];
        }
        return Json::encode($envelope);
    }

    /** config.json → ReadingProgressModel，null 表示这份配置没有可读进度。 */
    public static function progressFromConfig(array $payload, string $filename): ?ReadingProgressModel
    {
        $config = $payload['config'] ?? [];
        $rawProgress = $config['progress'] ?? null;
        $hasProgress = is_array($rawProgress) && count($rawProgress) >= 2;
        $current = 0;
        $total = 0;
        if ($hasProgress) {
            $current = (float)($rawProgress[0] ?? 0);
            $total = (float)($rawProgress[1] ?? 0);
        }
        $percent = $total > 0 ? round($current / $total * 100, 2) : 0.0;
        $locator = (string)($config['location'] ?? '');
        if ($locator === '') {
            $locator = (string)($config['xpointer'] ?? '');
        }

        $model = new ReadingProgressModel();
        $model->filename = $filename;
        $model->percent = max(0.0, min(100.0, $percent));
        $model->percentText = self::formatPercent($model->percent);
        $model->locator = $locator;
        $model->deviceId = (string)($payload['writerDeviceId'] ?? '');
        $model->shape = 'full';
        // Readest 的 config 合并按 config.updatedAt（信封 updatedAt 只是写者诊断时钟）。
        $model->timestamp = (int)($config['updatedAt'] ?? $payload['updatedAt'] ?? 0);
        $model->raw = Json::encode($payload);
        return $hasProgress || $locator !== '' ? $model : null;
    }

    /** config.json 中的 booknotes → 本系统注解模型（device_id=readest，单向拉取）。 */
    public static function annotationsFromConfig(array $payload, string $filename): array
    {
        $notes = $payload['booknotes'] ?? [];
        if (!is_array($notes)) {
            return [];
        }
        $models = [];
        foreach ($notes as $note) {
            if (!is_array($note) || ($note['deletedAt'] ?? null)) {
                continue;
            }
            $model = new AnnotationModel();
            $model->book_filename = $filename;
            $model->device_id = self::ANNOTATION_DEVICE;
            $type = (string)($note['type'] ?? 'highlight');
            $model->annotation_type = $type === 'annotation' ? 'highlight' : $type;
            $model->text = (string)($note['text'] ?? '');
            $model->note = (string)($note['note'] ?? '');
            $model->drawer = (string)($note['style'] ?? '');
            $color = $note['color'] ?? '';
            $model->color = is_array($color) ? (string)($color['style'] ?? '') : (string)$color;
            $model->page_ref = (string)($note['id'] ?? '');
            $model->pageno = (int)($note['page'] ?? 0);
            $model->pos0 = (string)($note['xpointer0'] ?? $note['cfi'] ?? '');
            $model->pos1 = (string)($note['xpointer1'] ?? '');
            $created = (int)($note['createdAt'] ?? 0);
            $model->datetime = gmdate('Y-m-d H:i:s', $created > 0 ? (int)($created / 1000) : 0);
            $updated = (int)($note['updatedAt'] ?? $created);
            $model->datetime_updated = gmdate('Y-m-d H:i:s', $updated > 0 ? (int)($updated / 1000) : 0);
            $models[] = $model;
        }
        return $models;
    }

    private static function formatPercent(float $percent): string
    {
        $text = rtrim(rtrim(sprintf('%.2f', $percent), '0'), '.');
        return $text === '' ? '0' : $text;
    }
}
