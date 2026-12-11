<?php

declare(strict_types=1);

namespace app\utils;

use app\database\dao\AnnotationDao;
use app\database\dao\BookDao;
use app\database\dao\PageStatDao;
use app\database\dao\ReadingProgressDao;
use app\database\model\AnnotationModel;
use app\database\model\BookModel;
use app\database\model\PageStatModel;
use app\database\model\ReadingProgressModel;
use nova\framework\core\Logger;
use nova\plugin\webdav\SimpleWebDAVClient;
use Throwable;

use function nova\framework\config;

/**
 * Readest WebDAV（坚果云）同步适配器。
 *
 * 布局：<root>/Readest/library.json + books/<hash>/{config.json, cover.png, 书文件}
 * - 手机 Readest App 的 WebDAV 同步目录。
 * - 坚果云上常见：hash 目录只有 config.json+cover.png（书文件没同步上来）
 *   ——config-only 目录照样入库，进度/划线是核心数据。
 *
 * device 号固定 readest；导入的进度不回流到 Moon 自己的 .po（SyncTask 已做设备隔离）。
 */
final class ReadestSyncAdapter
{
    public const DEVICE = 'readest';

    private const EBOOK_EXTS = [
        'epub', 'pdf', 'mobi', 'azw', 'azw3', 'azw4', 'fb2', 'cbz', 'cbt',
        'djvu', 'txt', 'doc', 'docx', 'rtf', 'odt', 'prc', 'pdb', 'chm', 'xps', 'kfx',
    ];

    /**
     * hash 数据目录里的书统一映射到正规书库 data/file/，并去掉历史时间戳后缀。
     *
     * <hash>/<书> 是 Readest App 的数据副本，不能当独立书目入库：
     * 否则每日导入会把已清理的重复书、带数字后缀书重新写回 book 表。
     * 书文件本身仍在 WebDAV 原位置不动，这里只规范月读 web 的记录路径。
     */
    private static function libraryBookPath(string $bookFile): string
    {
        $ext = pathinfo($bookFile, PATHINFO_EXTENSION);
        $stem = pathinfo($bookFile, PATHINFO_FILENAME);
        $stem = preg_replace('/[-_－]\d{10,16}$/u', '', $stem) ?? $stem;
        return 'data/file/' . $stem . ($ext === '' ? '' : '.' . $ext);
    }

    public static function probe(): array
    {
        $client = self::client();
        $booksDir = self::booksDir();
        $indexPath = self::findLibraryIndex($client, $booksDir);
        $index = $indexPath === '' ? null : self::readJson($client, $indexPath);
        $rows = $index === null ? [] : (array_is_list($index) ? $index : (array)($index['books'] ?? []));
        $dirs = 0;
        try {
            foreach ($client->listDir($booksDir) as $entry) {
                if (!empty($entry['is_dir']) && !str_starts_with((string)($entry['name'] ?? ''), '.')) {
                    $dirs++;
                }
            }
            $reachable = true;
        } catch (Throwable $e) {
            $reachable = false;
        }
        return [
            'booksDir' => $booksDir,
            'index' => $indexPath,
            'books' => count($rows),
            'bookDirs' => $dirs,
            'device' => self::DEVICE,
            'reachable' => $reachable,
        ];
    }

    /**
     * 从 Readest WebDAV 书架导入（library.json 书目 + hash 目录的进度/划线）。
     * 幂等可重复跑；只读导入，不回写 Readest。
     */
    public static function import(bool $withCovers = true): array
    {
        @set_time_limit(600);
        $result = [
            'booksDir' => '',
            'index' => '',
            'scanned' => 0,
            'books' => 0,
            'progress' => 0,
            'annotations' => 0,
            'covers' => 0,
            'errors' => [],
        ];

        $client = self::client();
        $booksDir = self::booksDir();
        if ($booksDir === '') {
            $booksDir = '/';
        }
        $result['booksDir'] = $booksDir;

        // 1. 书架索引
        $indexPath = self::findLibraryIndex($client, $booksDir);
        $result['index'] = $indexPath;
        $rows = [];
        if ($indexPath !== '') {
            $index = self::readJson($client, $indexPath);
            if ($index === null) {
                $result['errors'][] = 'library.json 下载或解析失败：' . $indexPath;
            } else {
                $rows = array_is_list($index) ? $index : (array)($index['books'] ?? []);
            }
        }
        $metaByHash = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hash = strtolower((string)($row['hash'] ?? ''));
            if ($hash === '' || !empty($row['deletedAt'])) {
                continue;
            }
            $metaByHash[$hash] = $row;
        }

        // 2. 遍历 books 目录
        try {
            $entries = $client->listDir($booksDir);
        } catch (Throwable $e) {
            $result['errors'][] = '列目录失败 ' . $booksDir . '：' . $e->getMessage();
            return $result;
        }

        $bookDao = BookDao::getInstance();
        foreach ($entries as $entry) {
            $name = (string)($entry['name'] ?? '');
            if ($name === '' || str_starts_with($name, '.')) {
                continue;
            }
            $dataDir = '';
            $hash = '';
            if (!empty($entry['is_dir'])) {
                $dataDir = $name;
                $hash = strtolower(self::hashFromName($name));
                try {
                    $children = $client->listDir($booksDir . '/' . $name);
                } catch (Throwable $e) {
                    $result['errors'][] = '列 hash 目录失败 ' . $name . '：' . $e->getMessage();
                    continue;
                }
                $bookFile = '';
                $hasCover = false;
                $hasConfig = false;
                foreach ($children as $child) {
                    $childName = (string)($child['name'] ?? '');
                    if ($childName === '' || !empty($child['is_dir'])) {
                        continue;
                    }
                    $lower = strtolower($childName);
                    if ($bookFile === '' && in_array(strtolower(pathinfo($childName, PATHINFO_EXTENSION)), self::EBOOK_EXTS, true)) {
                        $bookFile = $childName;
                    } elseif ($lower === 'cover.png') {
                        $hasCover = true;
                    } elseif ($lower === 'config.json') {
                        $hasConfig = true;
                    }
                }
                if ($bookFile === '' && !$hasConfig) {
                    // 只有 cover 的孤儿目录：不是书，跳过
                    continue;
                }
                if ($bookFile !== '') {
                    $rel = self::libraryBookPath($bookFile);
                } else {
                    // config-only 目录：书文件没同步上来。合成文件名入库，
                    // 进度/划线照常导入（核心数据）。
                    $meta = $hash !== '' ? ($metaByHash[$hash] ?? []) : [];
                    $title = (string)($meta['title'] ?? $meta['sourceTitle'] ?? self::titleFromDir($name));
                    $ext = strtolower((string)($meta['format'] ?? 'epub'));
                    if (!in_array($ext, self::EBOOK_EXTS, true)) {
                        $ext = 'epub';
                    }
                    $bookFile = $title . '.' . $ext;
                    $rel = self::libraryBookPath($bookFile);
                }
            } else {
                if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EBOOK_EXTS, true)) {
                    continue;
                }
                $rel = $name;
                $dataDir = '';
                $name = '';
            }

            $filename = self::normalizeBookPath($rel);
            if ($filename === '') {
                continue;
            }
            $result['scanned']++;

            $meta = $hash === '' ? [] : ($metaByHash[$hash] ?? []);
            if (!empty($meta['deletedAt'])) {
                continue;
            }

            // 3. 书目
            $book = $bookDao->getByFileName($filename) ?? new BookModel();
            $isNew = $book->id <= 0;
            $title = (string)($meta['title'] ?? $meta['sourceTitle'] ?? '');
            if ($title === '' && $dataDir !== '') {
                $title = self::titleFromDir($dataDir);
            }
            if ($title === '') {
                $title = preg_replace('/\.[^.]+$/', '', basename($rel)) ?: basename($rel);
            }
            $author = (string)($meta['author'] ?? '');
            $description = '';
            if (is_array($meta['metadata'] ?? null)) {
                $description = (string)($meta['metadata']['description'] ?? '');
            }
            // config-only 目录在 library.json 里没有元数据时，titleFromDir 会返回 hash 目录名。
            // 拿 hash 当书名入库会制造一批「无书名、无书文件、无阅读数据」的占位垃圾。
            // 这类目录不建 book 记录，但下面的进度/划线照常导入。
            $isHashTitle = preg_match('/^[0-9a-f]{32}$/i', $title) === 1;
            if ($isHashTitle) {
                $result['skipped_no_meta'] = ($result['skipped_no_meta'] ?? 0) + 1;
            } else {
                if ($isNew) {
                    $book->filename = $filename;
                    $book->deviceId = self::DEVICE;
                    $book->addTime = (int)($meta['createdAt'] ?? (time() * 1000));
                }
                $book->bookName = $title;
                if ($author !== '') {
                    $book->author = $author;
                }
                if ($description !== '' && $book->description === '') {
                    $book->description = $description;
                }
                // 来源为 Readest：不制造「本地编辑」水位，避免 Moon sync 反向覆盖
                $book->update_at = 0;
                $bookDao->applyCategoryHidden($book);
                try {
                    $bookDao->insertModel($book, true);
                    $result['books']++;
                } catch (Throwable $e) {
                    $result['errors'][] = '入库失败 ' . $filename . '：' . $e->getMessage();
                    continue;
                }

                // 3.5) KOReader 指纹：md5(basename)，Kindle 直连同步时按它认书
                self::ensureFingerprint($filename);
            }

            // 4. 封面
            if ($withCovers && $hasCover) {
                try {
                    if (self::cacheCover($client, $booksDir, $dataDir, $filename)) {
                        $result['covers']++;
                    }
                } catch (Throwable $e) {
                    // 封面失败不影响主流程
                }
            }

            // 5. 进度 + 划线：config.json（官方信封或扁平格式）
            if ($hasConfig) {
                $config = self::readJson($client, $booksDir . '/' . $dataDir . '/config.json');
                if ($config === null) {
                    $result['errors'][] = 'config.json 解析失败：' . $rel;
                    continue;
                }
                self::applyProgress($filename, $config, $result);
                self::applyAnnotations($filename, $config, $result);
            }
        }

        return $result;
    }

    /** Web 端阅读器上报进度时写回 Readest config.json。 */
    public static function pushProgress(string $filename, float $percent, string $locator): bool
    {
        $client = self::client();
        $booksDir = self::booksDir();
        $hash = self::hashFromName($filename);
        if ($hash === '') {
            return false;
        }
        $remote = $booksDir . '/' . $hash . '/config.json';
        $config = self::readJson($client, $remote) ?? [];

        $now = (int)(microtime(true) * 1000);
        $progress = $config['progress'] ?? null;
        $total = is_array($progress) ? (float)($progress[1] ?? 0) : 100.0;
        if ($total <= 0) {
            $total = 100;
        }
        $percent = max(0, min(100, $percent));
        $config['progress'] = [(int)round($percent / 100 * $total), (int)$total];
        if ($locator !== '') {
            $config['location'] = $locator;
        }
        $config['progressUpdatedAt'] = $now;
        $config['updatedAt'] = $now;

        $tmp = sys_get_temp_dir() . '/readest_push_' . $hash . '.json';
        file_put_contents($tmp, json_encode($config, JSON_UNESCAPED_UNICODE));
        $ok = $client->upload($tmp, $remote);
        @unlink($tmp);
        return $ok;
    }

    // ---------------------------------------------------------------- helpers

    private static function client(): SimpleWebDAVClient
    {
        $url = (string)(config('webdav.url') ?? '');
        $username = (string)(config('webdav.username') ?? '');
        $password = (string)(config('webdav.password') ?? '');
        return new SimpleWebDAVClient($url, $username, $password);
    }

    /** Readest 布局：<webdav.path>/Readest/books（path 为空则 /Readest/books）。 */
    private static function booksDir(): string
    {
        $root = trim((string)(config('webdav.path') ?? ''), '/');
        if ($root === '') {
            $root = 'Readest';
        } else {
            $parts = explode('/', $root);
            $last = strtolower((string)(end($parts) ?: ''));
            $prev = strtolower((string)($parts[count($parts) - 2] ?? ''));
            if ($last === 'readest' || ($last === 'books' && $prev === 'readest')) {
                $root = implode('/', array_slice($parts, 0, $last === 'books' ? -1 : null));
            } else {
                $root = $root . '/Readest';
            }
        }
        return '/' . trim($root, '/') . '/books';
    }

    private static function findLibraryIndex(SimpleWebDAVClient $client, string $booksDir): string
    {
        $candidates = [$booksDir . '/library.json', dirname($booksDir) . '/library.json'];
        foreach ($candidates as $path) {
            $tmp = sys_get_temp_dir() . '/readest_lib_probe.json';
            if ($client->download($path, $tmp)) {
                @unlink($tmp);
                return $path;
            }
        }
        return '';
    }

    private static function readJson(SimpleWebDAVClient $client, string $remote): ?array
    {
        $tmp = sys_get_temp_dir() . '/readest_cfg_' . md5($remote) . '.json';
        if (!$client->download($remote, $tmp)) {
            return null;
        }
        $data = json_decode(file_get_contents($tmp), true);
        @unlink($tmp);
        return is_array($data) ? $data : null;
    }

    private static function cacheCover(SimpleWebDAVClient $client, string $booksDir, string $dataDir, string $filename): bool
    {
        if ($dataDir === '') {
            return false;
        }
        $remote = $booksDir . '/' . $dataDir . '/cover.png';
        $tmp = sys_get_temp_dir() . '/readest_cover_' . md5($filename) . '.png';
        if (!$client->download($remote, $tmp)) {
            return false;
        }
        $cover = (new \app\utils\BookManager\CoverManager())->uploadCover($tmp, $filename);
        @unlink($tmp);
        return $cover;
    }

    private static function applyProgress(string $filename, array $config, array &$result): void
    {
        try {
            // 兼容两种结构：官方信封 {config:{progress,...}} 与扁平 {progress,...}
            $envelope = is_array($config['config'] ?? null) ? $config['config'] : $config;
            $progress = $envelope['progress'] ?? null;
            $updatedAt = (int)($envelope['progressUpdatedAt'] ?? $envelope['updatedAt'] ?? 0);
            if ($updatedAt <= 0) {
                $updatedAt = (int)($config['updatedAt'] ?? 0);
            }
            if ($updatedAt <= 0) {
                $updatedAt = (int)(microtime(true) * 1000);
            }
            $location = (string)($envelope['location'] ?? '');
            if ($progress === null && $location === '') {
                return;
            }
            $total = is_array($progress) ? (float)($progress[1] ?? 0) : 0;
            $current = is_array($progress) ? (float)($progress[0] ?? 0) : 0;
            $percent = $total > 0 ? min(100, round($current / $total * 100, 2)) : 0;

            $dao = ReadingProgressDao::getInstance();
            $existing = $dao->getByFilename($filename);
            if ($existing !== null && $existing->timestamp >= $updatedAt) {
                return; // 本地不旧于远端
            }
            $model = $existing ?? new ReadingProgressModel();
            $model->filename = $filename;
            $model->percent = $percent;
            $model->percentText = rtrim(rtrim(sprintf('%.2f', $percent), '0'), '.');
            $model->locator = $location;
            $model->deviceId = self::DEVICE;
            $model->shape = 'full';
            $model->timestamp = $updatedAt;
            $model->raw = sprintf('%s*0@0#0:%s%%', self::DEVICE, $model->percentText);
            $dao->insertModel($model, true);
            $result['progress']++;
        } catch (Throwable $e) {
            $result['errors'][] = '进度导入失败 ' . $filename . '：' . $e->getMessage();
        }
    }

    private static function applyAnnotations(string $filename, array $config, array &$result): void
    {
        try {
            $booknotes = $config['booknotes'] ?? null;
            if (!is_array($booknotes) || $booknotes === []) {
                return;
            }
            $models = [];
            foreach ($booknotes as $note) {
                if (!is_array($note)) {
                    continue;
                }
                $m = new AnnotationModel();
                $m->book_filename = $filename;
                $m->device_id = self::DEVICE;
                $m->text = (string)($note['text'] ?? '');
                $m->note = (string)($note['note'] ?? '');
                // Readest 原始类型（ink/annotation/notebook 等）归一化为 web 三种类型
                $rawType = (string)($note['type'] ?? 'highlight');
                $m->annotation_type = match ($rawType) {
                    'highlight' => 'highlight',
                    'note' => 'note',
                    'bookmark' => 'bookmark',
                    'ink', 'annotation' => 'note',
                    default => ($m->text !== '' || $m->note !== '') ? 'note' : 'bookmark',
                };
                $m->color = (string)($note['color'] ?? '');
                $m->chapter = (string)($note['chapter'] ?? '');
                $m->pos0 = (string)($note['pos0'] ?? '');
                $m->pos1 = (string)($note['pos1'] ?? '');
                $m->datetime = (string)($note['datetime'] ?? '');
                if ($m->text === '' && $m->note === '') {
                    continue;
                }
                $models[] = $m;
            }
            if ($models === []) {
                return;
            }
            $annotationDao = AnnotationDao::getInstance();
            $r = $annotationDao->replaceSnapshot($filename, self::DEVICE, $models);
            $result['annotations'] += $r['upserted'];
        } catch (Throwable $e) {
            $result['errors'][] = '划线导入失败 ' . $filename . '：' . $e->getMessage();
        }
    }

    /** 目录名 → hash：纯 hash 直接取；「书名-hash」取尾部。 */
    private static function hashFromName(string $name): string
    {
        $name = trim($name, '/');
        if (preg_match('/^[0-9a-f]{32}$/i', $name)) {
            return strtolower($name);
        }
        if (preg_match('/-([0-9a-f]{32})$/i', $name, $m)) {
            return strtolower($m[1]);
        }
        return '';
    }

    /** hash 目录名 → 可读书名（取尾部连字符后的可读段）。 */
    private static function titleFromDir(string $name): string
    {
        $parts = explode('/', $name);
        $last = end($parts) ?: $name;
        $last = preg_replace('/-[0-9a-f]{32}$/i', '', $last);
        return trim($last) ?: $name;
    }

    /** KOReader 指纹：md5(basename) → filename，让 Kindle 直连同步能认书。 */
    private static function ensureFingerprint(string $filename): void
    {
        try {
            $pdo = new \PDO('sqlite:' . RUNTIME_PATH . DS . 'storage' . DS . 'book', null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS book_fingerprint (
                    filename TEXT PRIMARY KEY,
                    koreader_md5 TEXT,
                    modu_md5 TEXT,
                    filename_md5 TEXT,
                    computed_at INTEGER
                )'
            );
            $basename = basename($filename);
            $md5 = md5($basename);
            $stmt = $pdo->prepare(
                'INSERT INTO book_fingerprint (filename, koreader_md5, filename_md5, computed_at)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT(filename) DO UPDATE SET
                   koreader_md5=excluded.koreader_md5, filename_md5=excluded.filename_md5,
                   computed_at=excluded.computed_at'
            );
            $stmt->execute([$filename, $md5, $md5, time() * 1000]);
        } catch (Throwable $e) {
            // 指纹失败不影响导入主流程
        }
    }

    private static function normalizeBookPath(string $filename): string
    {
        $filename = trim(str_replace(['\\', '%'], ['/', '-'], $filename), '/');
        if ($filename === '') {
            return '';
        }
        $parts = [];
        foreach (explode('/', $filename) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                if ($part === '..') {
                    return '';
                }
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    // ------------------------------------------------------------ 月读 → Readest 导出

    /**
     * 月读 → Readest WebDAV 导出（进度 / 划线 / 阅读统计）。
     * 只导出非 readest 设备产生的数据，避免与 Readest 自身数据重复计数。
     * 幂等：config.json 增量合并（按 pos+text 去重），stats.json 全量重写。
     * 由 SyncTask 每小时调用；失败不抛，由调用方记录。
     */
    public static function exportMoonData(): array
    {
        $result = ['progress' => 0, 'annotations' => 0, 'stats' => 0, 'errors' => []];
        try {
            $result['progress'] = self::exportMoonProgress();
        } catch (Throwable $e) {
            $result['errors'][] = '进度导出失败：' . $e->getMessage();
        }
        try {
            $result['annotations'] = self::exportMoonAnnotations();
        } catch (Throwable $e) {
            $result['errors'][] = '划线导出失败：' . $e->getMessage();
        }
        try {
            $result['stats'] = self::exportMoonStats();
        } catch (Throwable $e) {
            $result['errors'][] = '统计导出失败：' . $e->getMessage();
        }
        return $result;
    }

    /** Kindle（moonreader 等）进度 → books/<hash>/config.json。 */
    private static function exportMoonProgress(): int
    {
        $dao = ReadingProgressDao::getInstance();
        $rows = $dao->getUpdatedSince(0);
        if ($rows === []) {
            return 0;
        }
        $client = self::client();
        $booksDir = self::booksDir();
        $exported = 0;
        foreach ($rows as $row) {
            if ($row->deviceId === self::DEVICE) {
                continue; // Readest 自己产生的进度不回流
            }
            $hash = self::hashForBook($row->filename);
            if ($hash === '') {
                continue;
            }
            $remote = $booksDir . '/' . $hash . '/config.json';
            $config = self::readJson($client, $remote) ?? [];
            $total = 100;
            if (is_array($config['progress'] ?? null)) {
                $total = (int)($config['progress'][1] ?? 100);
            }
            if ($total <= 0) {
                $total = 100;
            }
            $percent = max(0.0, min(100.0, (float)$row->percent));
            $config['progress'] = [(int)round($percent / 100 * $total), (int)$total];
            if ($row->locator !== '') {
                $config['location'] = $row->locator;
            }
            $config['progressUpdatedAt'] = (int)$row->timestamp;
            $config['updatedAt'] = (int)$row->timestamp;
            if (self::writeJson($client, $remote, $config)) {
                $exported++;
            }
        }
        return $exported;
    }

    /** 月读划线 → books/<hash>/config.json 的 booknotes（增量合并）。 */
    private static function exportMoonAnnotations(): int
    {
        $dao = AnnotationDao::getInstance();
        $rows = $dao->getAllRows();
        $byBook = [];
        foreach ($rows as $row) {
            if ($row->device_id === self::DEVICE) {
                continue;
            }
            $byBook[$row->book_filename][] = $row;
        }
        if ($byBook === []) {
            return 0;
        }
        $client = self::client();
        $booksDir = self::booksDir();
        $exported = 0;
        foreach ($byBook as $filename => $items) {
            $hash = self::hashForBook($filename);
            if ($hash === '') {
                continue;
            }
            $remote = $booksDir . '/' . $hash . '/config.json';
            $config = self::readJson($client, $remote) ?? [];
            $booknotes = is_array($config['booknotes'] ?? null) ? $config['booknotes'] : [];
            $seen = [];
            foreach ($booknotes as $n) {
                if (is_array($n)) {
                    $seen[] = (string)($n['pos0'] ?? '') . '|' . (string)($n['pos1'] ?? '') . '|' . (string)($n['text'] ?? '');
                }
            }
            $added = 0;
            foreach ($items as $item) {
                $key = $item->pos0 . '|' . $item->pos1 . '|' . $item->text;
                if (in_array($key, $seen, true)) {
                    continue;
                }
                $seen[] = $key;
                $booknotes[] = [
                    'type' => match ($item->annotation_type) {
                        'note' => 'note',
                        'bookmark' => 'bookmark',
                        default => 'highlight',
                    },
                    'text' => $item->text,
                    'note' => $item->note,
                    'color' => $item->color,
                    'chapter' => $item->chapter,
                    'pos0' => $item->pos0,
                    'pos1' => $item->pos1,
                    'datetime' => $item->datetime,
                ];
                $added++;
            }
            if ($added === 0) {
                continue;
            }
            $config['booknotes'] = $booknotes;
            $config['updatedAt'] = (int)(microtime(true) * 1000);
            if (self::writeJson($client, $remote, $config)) {
                $exported += $added;
            }
        }
        return $exported;
    }

    /** 月读阅读事件 → <root>/Readest/statistics-sync/readest/stats.json（全量重写）。 */
    private static function exportMoonStats(): int
    {
        $dao = PageStatDao::getInstance();
        $rows = $dao->getAllRows();
        $byBook = [];
        foreach ($rows as $row) {
            if ($row->device_id === self::DEVICE) {
                continue;
            }
            if ($row->duration <= 0) {
                continue;
            }
            if (!isset($byBook[$row->book_filename])) {
                $byBook[$row->book_filename] = ['events' => [], 'totalPages' => 0];
            }
            $byBook[$row->book_filename]['totalPages'] = max($byBook[$row->book_filename]['totalPages'], (int)$row->total_pages);
            $byBook[$row->book_filename]['events'][] = [
                'page' => (int)$row->page,
                'startTime' => (int)$row->start_time,
                'duration' => (int)$row->duration,
                'totalPages' => (int)$row->total_pages,
            ];
        }
        if ($byBook === []) {
            return 0;
        }
        $client = self::client();
        $remote = dirname(self::booksDir()) . '/statistics-sync/' . self::DEVICE . '/stats.json';
        $outBooks = [];
        $outEvents = [];
        foreach ($byBook as $filename => $data) {
            $hash = self::hashForBook($filename);
            if ($hash === '') {
                continue;
            }
            $book = BookDao::getInstance()->getByFileName($filename);
            $outBooks[] = [
                'bookMd5' => $hash,
                'title' => $book !== null ? $book->bookName : $filename,
                'authors' => $book !== null ? $book->author : '',
            ];
            foreach ($data['events'] as $event) {
                $event['bookMd5'] = $hash;
                $outEvents[] = $event;
            }
        }
        if ($outEvents === []) {
            return 0;
        }
        $snapshot = [
            'version' => 1,
            'deviceId' => self::DEVICE,
            'lastSyncedAt' => (int)(microtime(true) * 1000),
            'books' => $outBooks,
            'events' => $outEvents,
        ];
        return self::writeJson($client, $remote, $snapshot) ? count($outEvents) : 0;
    }

    /**
     * Readest 设备统计 → page_stat（device_id = 设备目录名）。
     *
     * Readest App 每次 WebDAV 同步都全量写
     * <root>/Readest/statistics-sync/<deviceId>/stats.json；本服务轮询各设备目录，
     * 事件按 (device_id, book, page, start_time) 幂等合并，同键取最长 duration
     * （与 Readest applyRemoteEvents 的 max 规则一致）。
     * 跳过 'readest' 目录：那是本服务自己导出的 Kindle 事件，避免回环。
     */
    public static function importReadestStats(): int
    {
        $client = self::client();
        $dir = dirname(self::booksDir()) . '/statistics-sync';        try {
            $entries = $client->listDir($dir);
        } catch (Throwable $e) {
            return 0; // 目录不存在（Readest 从未同步过统计）
        }

        $dao = PageStatDao::getInstance();
        $hashToName = self::hashToLibraryName();
        $imported = 0;

        foreach ($entries as $entry) {
            $name = (string)($entry['name'] ?? '');
            if ($name === '' || $name === 'readest' || ($entry['is_dir'] ?? false) !== true) {
                continue;
            }
            $snapshot = self::readJson($client, $dir . '/' . $name . '/stats.json');
            if (!is_array($snapshot)) {
                continue;
            }
            foreach ((array)($snapshot['events'] ?? []) as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $hash = strtolower(trim((string)($ev['bookMd5'] ?? $ev['book_hash'] ?? '')));
                $start = (int)($ev['startTime'] ?? $ev['start_time'] ?? 0);
                $duration = (int)($ev['duration'] ?? 0);
                $page = (int)($ev['page'] ?? 0);
                if ($hash === '' || $start <= 0 || $duration <= 0) {
                    continue;
                }
                $filename = $hashToName[$hash]
                    ?? (string)($ev['bookTitle'] ?? '') . '.epub';
                if ($filename === '.epub') {
                    continue;
                }

                $existing = $dao->find(null, [
                    'device_id' => $name,
                    'book_filename' => $filename,
                    'page' => $page,
                    'start_time' => $start,
                ]);
                if ($existing !== null) {
                    if ($existing->duration >= $duration) {
                        continue; // 幂等：已收录且不更短
                    }
                    $existing->duration = $duration;
                    $existing->total_pages = max($existing->total_pages, (int)($ev['totalPages'] ?? $ev['total_pages'] ?? 0));
                    $dao->updateModel($existing);
                } else {
                    $stat = new PageStatModel();
                    $stat->book_filename = $filename;
                    $stat->device_id = $name;
                    $stat->page = $page;
                    $stat->start_time = $start;
                    $stat->duration = $duration;
                    $stat->total_pages = (int)($ev['totalPages'] ?? $ev['total_pages'] ?? 0);
                    $dao->upsert($stat);
                }
                $imported++;
            }
        }
        return $imported;
    }

    /** Readest hash → 书库文件名（DB hash 列，一次查询）。 */
    private static function hashToLibraryName(): array
    {
        $rows = BookDao::getInstance()
            ->select('hash', 'filename')
            ->commit(object: false);

        $map = [];
        foreach ($rows as $r) {
            $hash = strtolower(trim((string)($r['hash'] ?? '')));
            $name = (string)($r['filename'] ?? '');
            if ($hash !== '' && $name !== '' && !isset($map[$hash])) {
                $map[$hash] = $name;
            }
        }
        return $map;
    }

    /** filename → Readest hash。DB 缓存 → downloadUrl 现算（partial MD5），再核对 library.json 收录。 */
    private static function hashForBook(string $filename): string
    {
        static $libHashes = null;
        if ($libHashes === null) {
            $libHashes = self::libraryHashes();
        }
        if ($libHashes === false) {
            return ''; // library.json 不可用：宁可跳过也不写幽灵目录
        }
        $book = BookDao::getInstance()->getByFileName($filename);
        if ($book === null) {
            return '';
        }
        if ($book->hash !== '' && isset($libHashes[$book->hash])) {
            return strtolower($book->hash);
        }
        $hash = self::hashFromName($book->downloadUrl);
        if ($hash !== '' && isset($libHashes[$hash])) {
            return $hash;
        }
        // 兜底：从 WebDAV 下载书文件现算 partial MD5（Readest 与服务端同一算法）。
        $computed = self::computeHashFromRemote($book);
        if ($computed !== '' && isset($libHashes[$computed])) {
            self::cacheBookHash($filename, $computed);
            return $computed;
        }
        return '';
    }

    /** library.json 的 hash 集合（false = 获取失败）。 */
    private static function libraryHashes(): array|false
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        try {
            $client = self::client();
            $indexPath = self::findLibraryIndex($client, self::booksDir());
            if ($indexPath === '') {
                return false;
            }
            $index = self::readJson($client, $indexPath);
            $rows = $index === null ? [] : (array_is_list($index) ? $index : (array)($index['books'] ?? []));
            $set = [];
            foreach ($rows as $row) {
                $hash = strtolower((string)($row['hash'] ?? ''));
                if (preg_match('/^[0-9a-f]{32}$/', $hash)) {
                    $set[$hash] = true;
                }
            }
            $cache = $set;
            return $set;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** 从 downloadUrl 下载书文件并算 partial MD5（与 Readest utils/md5.ts 一致）。 */
    private static function computeHashFromRemote(BookModel $book): string
    {
        $url = trim((string)$book->downloadUrl, '/');
        if ($url === '' || !preg_match('/\.(epub|pdf|mobi|azw3?|txt|cbz|cbr)$/i', $url)) {
            return '';
        }
        $tmp = sys_get_temp_dir() . '/readest_hash_' . md5($book->filename) . '.tmp';
        try {
            $client = self::client();
            if (!$client->download($url, $tmp)) {
                return '';
            }
            $hash = self::partialMd5($tmp);
            return $hash;
        } catch (Throwable $e) {
            return '';
        } finally {
            @unlink($tmp);
        }
    }

    /** 把现算的 hash 写回 books.hash 列（失败不影响导出）。 */
    private static function cacheBookHash(string $filename, string $hash): void
    {
        try {
            $pdo = new \PDO('sqlite:' . RUNTIME_PATH . DS . 'storage' . DS . 'book', null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $stmt = $pdo->prepare(
                'UPDATE book SET hash = ? WHERE filename = ? AND (hash IS NULL OR hash = \'\')'
            );
            $stmt->execute([$hash, $filename]);
        } catch (Throwable $e) {
            // 缓存写入失败不影响本次导出
        }
    }

    /** 与 Readest utils/md5.ts partialMD5Ranges 一致的分块范围。 */
    private static function partialMd5Ranges(int $size): array
    {
        $ranges = [];
        for ($i = -1; $i <= 10; $i++) {
            // JS 32 位语义：负位移按 0 处理
            $start = $i < 0 ? 0 : min($size, 1024 << (2 * $i));
            $end = min($start + 1024, $size);
            if ($start >= $size) {
                break;
            }
            $ranges[] = [$start, $end];
        }
        return $ranges;
    }

    private static function partialMd5(string $path): string
    {
        $size = filesize($path);
        if ($size <= 0) {
            return md5('');
        }
        $ctx = hash_init('md5');
        foreach (self::partialMd5Ranges($size) as $range) {
            $fp = fopen($path, 'rb');
            if ($fp === false) {
                continue;
            }
            fseek($fp, $range[0]);
            $left = $range[1] - $range[0];
            while ($left > 0) {
                $chunk = fread($fp, min(65536, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($ctx, $chunk);
                $left -= strlen($chunk);
            }
            fclose($fp);
        }
        return hash_final($ctx);
    }

    private static function writeJson(SimpleWebDAVClient $client, string $remote, array $data): bool
    {
        $tmp = sys_get_temp_dir() . '/readest_export_' . md5($remote) . '.json';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE));
        $ok = $client->upload($tmp, $remote);
        @unlink($tmp);
        return $ok;
    }
}
