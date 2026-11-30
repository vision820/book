<?php

declare(strict_types=1);

namespace app\utils;

use app\database\model\BookModel;

use function nova\framework\config;

/**
 * Readest 文件同步布局（冻结的 wire 契约，与 Readest 客户端保持一致）。
 *
 *   <webdav.path>/
 *     Readest/
 *       library.json              共享书架索引
 *       books/
 *         <hash>/
 *           <安全书名>.<ext>       书籍文件
 *           cover.png             封面
 *           config.json           进度 / 书签 / 注解
 *
 * 对应 Readest 源码 apps/readest-app/src/services/sync/file/layout.ts。
 * 目录名大小写不能改：books 是小写，library.json 在 Readest/ 根部。
 */
final class ReadestLayout
{
    public const BASE_DIR = 'Readest';
    public const BOOKS_DIR = 'books';
    public const LIBRARY_FILE = 'library.json';
    public const CONFIG_FILE = 'config.json';
    public const COVER_FILE = 'cover.png';
    public const WRITER_VERSION = 'readest-webdav-1';

    /**
     * JS `1024 << (2*i)`（i=-1..10）的实际取值。i=-1 在 JS 32 位左移下溢出为 0，
     * 不能按数学整除推算；这里直接固化字节偏移，保证跨语言 hash 一致。
     */
    private const PARTIAL_OFFSETS = [
        0, 1024, 4096, 16384, 65536, 262144,
        1048576, 4194304, 16777216, 67108864, 268435456, 1073741824,
    ];

    /** Readest 可识别的格式后缀（libs/document.ts::EXTS）。 */
    private const FORMATS = [
        'epub' => 'EPUB', 'pdf' => 'PDF', 'mobi' => 'MOBI', 'azw' => 'AZW',
        'azw3' => 'AZW3', 'cbz' => 'CBZ', 'fb2' => 'FB2', 'fbz' => 'FBZ',
        'txt' => 'TXT', 'md' => 'MD', 'html' => 'HTML', 'htm' => 'HTML',
    ];

    /**
     * WebDAV 根路径。用户填的是 Readest「远端路径」，默认根目录。
     * 若已经把路径指到 .../Readest，就原样当作 Readest 目录，避免拼出 Readest/Readest。
     */
    public static function root(): string
    {
        $raw = (string)(config('webdav.path') ?? '');
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', trim($raw))) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return '/';
            }
            $parts[] = $part;
        }
        if ($parts === []) {
            return '/';
        }
        // 老配置把静读天下目录填进 webdav.path；Readest 的 root 是它的上一级。
        if (count($parts) >= 2 && $parts[count($parts) - 2] === 'Apps'
            && strtolower($parts[count($parts) - 1]) === 'books') {
            array_pop($parts);
            array_pop($parts);
            return $parts === [] ? '/' : '/' . implode('/', $parts);
        }
        return '/' . implode('/', $parts);
    }

    /** Readest 同步目录的绝对路径。 */
    public static function base(): string
    {
        $root = self::root();
        $parts = $root === '/' ? [] : explode('/', trim($root, '/'));
        $last = strtolower((string)(end($parts) ?: ''));
        $prev = strtolower((string)($parts[count($parts) - 2] ?? ''));
        // 用户如果把 webdav.path 直接指到 Readest/ 或 Readest/books/，不要拼出双层目录。
        if ($last === strtolower(self::BASE_DIR)) {
            return $root;
        }
        if ($last === strtolower(self::BOOKS_DIR) && $prev === strtolower(self::BASE_DIR)) {
            return '/' . implode('/', array_slice($parts, 0, -1));
        }
        return $root === '/' ? '/' . self::BASE_DIR : $root . '/' . self::BASE_DIR;
    }

    public static function booksDir(): string
    {
        return self::base() . '/' . self::BOOKS_DIR;
    }

    public static function libraryJson(): string
    {
        return self::base() . '/' . self::LIBRARY_FILE;
    }

    public static function bookDir(string $hash): string
    {
        return self::booksDir() . '/' . $hash;
    }

    public static function configJson(string $hash): string
    {
        return self::bookDir($hash) . '/' . self::CONFIG_FILE;
    }

    public static function cover(string $hash): string
    {
        return self::bookDir($hash) . '/' . self::COVER_FILE;
    }

    /** 书籍文件在 hash 目录里的显示名：<安全书名>.<格式后缀>。 */
    public static function bookFile(string $hash, string $title, string $format): string
    {
        $ext = self::extForFormat($format);
        $name = self::safeFileName($title !== '' ? $title : $hash);
        return self::bookDir($hash) . '/' . $name . '.' . $ext;
    }

    /** 与 Readest makeSafeFilename 一致的清洗规则。 */
    public static function safeFileName(string $name): string
    {
        $safe = preg_replace('/[<>:%#"\/\\\\|?*\x00-\x1F]/', '_', $name) ?? $name;
        $safe = trim($safe);
        if (preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i', $safe) === 1) {
            $safe .= '_';
        }
        if (strlen($safe) > 250) {
            $chars = preg_split('//u', $safe, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            while ($chars !== [] && strlen(implode('', $chars)) > 250) {
                array_pop($chars);
            }
            $safe = implode('', $chars);
        }
        return $safe;
    }

    public static function formatFor(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return self::FORMATS[$ext] ?? 'EPUB';
    }

    public static function extForFormat(string $format): string
    {
        $format = strtoupper($format);
        foreach (self::FORMATS as $ext => $fmt) {
            if ($fmt === $format) {
                return $ext === 'htm' ? 'html' : $ext;
            }
        }
        return 'epub';
    }

    /**
     * Readest / KOReader 的 partial MD5：在文件固定偏移处各取 1024 字节拼接后取 MD5。
     * 与 Readest utils/md5.ts::partialMD5 逐字节一致，所以两台设备算出的 hash 相同。
     */
    public static function partialMd5(string $path): string
    {
        $size = is_file($path) ? (int)filesize($path) : 0;
        $ctx = hash_init('md5');
        $handle = $size > 0 ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return hash_final($ctx);
        }
        foreach (self::PARTIAL_OFFSETS as $start) {
            $start = min($size, $start);
            if ($start >= $size) {
                break;
            }
            fseek($handle, $start);
            hash_update($ctx, (string)fread($handle, min(1024, $size - $start)));
        }
        fclose($handle);
        return hash_final($ctx);
    }

    /**
     * 书名/作者/identifier 拼成的 metaHash，对应 Readest utils/book.ts::getMetadataHash。
     * Readest 用 JS String.normalize('NFC')；PHP 没有 intl 时退化为原串。
     */
    public static function metaHash(string $title, string $author, string $identifiers = '', string $filename = ''): string
    {
        $ids = array_filter(array_map('trim', explode(',', $identifiers)), static fn (string $id): bool => $id !== '');
        $normalizedIds = implode(',', array_map([self::class, 'normalizeIdentifier'], $ids));
        $source = $title . '|' . $author . '|' . $normalizedIds;
        if ($filename !== '') {
            $source .= '|' . $filename;
        }
        if (function_exists('normalizer_normalize')) {
            $normalized = normalizer_normalize($source, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                $source = $normalized;
            }
        }
        return md5($source);
    }

    /** Readest 只在 PDF/HTML 上用导入文件名给 metaHash 加盐。 */
    public static function metaHashForBook(BookModel $book, array $metadata = []): string
    {
        $filename = basename($book->filename);
        $sourceTitle = preg_replace('/\.[^.]+$/', '', $filename) ?: $filename;
        $title = trim((string)($metadata['title'] ?? ($book->bookName !== '' ? $book->bookName : $sourceTitle)));
        $author = trim((string)($metadata['author'] ?? $book->author));
        $rawIds = $metadata['identifiers'] ?? [];
        if (!is_array($rawIds)) {
            $rawIds = [$rawIds];
        }
        if ($rawIds === [] && isset($metadata['isbn'])) {
            $rawIds = [$metadata['isbn']];
        }
        // Readest 优先 uuid > calibre > isbn；找到后只用这一个 identifier。
        $preferred = null;
        foreach (['uuid', 'calibre', 'isbn'] as $scheme) {
            foreach ($rawIds as $id) {
                if (stripos((string)$id, $scheme) !== false) {
                    $preferred = (string)$id;
                    break 2;
                }
            }
        }
        $ids = $preferred !== null ? [$preferred] : array_map('strval', $rawIds);
        $identifier = implode(',', $ids);
        $salted = in_array(strtoupper(self::formatFor($filename)), ['PDF', 'HTML'], true);
        return self::metaHash($title, $author, $identifier, $salted ? $sourceTitle : '');
    }

    /** JS normalizeIdentifier 的等价实现。 */
    private static function normalizeIdentifier(string $identifier): string
    {
        if (str_contains($identifier, 'urn:')) {
            $parts = explode(':', $identifier);
            return (string)end($parts);
        }
        $pos = strpos($identifier, ':');
        return $pos === false ? $identifier : substr($identifier, $pos + 1);
    }

    /** 从文件名兜底生成一个稳定的 hash（仅在拿不到文件字节时使用）。 */
    public static function hashFromFilename(string $filename): string
    {
        return md5(self::safeFileName(basename($filename)));
    }

    /** 取出已在库中的 hash；没有则按需从本地文件字节计算并写回。 */
    public static function ensureHash(BookModel $book, string $localFile = ''): string
    {
        if ($book->hash !== '') {
            return $book->hash;
        }
        if ($localFile !== '' && is_file($localFile)) {
            $book->hash = self::partialMd5($localFile);
        } else {
            $book->hash = self::hashFromFilename($book->filename);
        }
        return $book->hash;
    }
}
