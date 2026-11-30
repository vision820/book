<?php

declare(strict_types=1);

namespace app\utils\BookManager;

use app\database\dao\BookDao;
use app\database\model\BookModel;
use app\utils\ReadestLayout;
use nova\plugin\webdav\SimpleWebDAVClient;

use function nova\framework\config;

use nova\framework\core\File;
use nova\framework\core\Instance;

/**
 * 所有 WebDAV 管理器的公共基类。
 *
 * 远端布局已换成 Readest 的 <root>/Readest/books/<hash>/，不再使用静读天下的
 * Apps/Books/.Moon+ 目录。本类保留原有的方法名，调用方只需替换路径语义。
 */
class BaseManager extends Instance
{
    protected SimpleWebDAVClient $client;

    public string $deviceId = "";

    protected string $path = "";

    protected string $runtime = "";

    /** @var array<string, bool> 本进程内已确认存在的远端目录 */
    private array $ensuredDirs = [];

    public function __construct()
    {
        $this->runtime = RUNTIME_PATH . DS . "books" . DS;
        File::mkDir($this->runtime);
        $url = config('webdav.url');
        $username = config('webdav.username');
        $password = config('webdav.password');
        $this->deviceId = (string)(config('webdav.deviceId') ?? "");
        if ($this->deviceId === "") {
            $this->deviceId = (string)(time() * 1000);
            config('webdav.deviceId', $this->deviceId);
        }
        $this->path = ReadestLayout::base();

        $this->client = new SimpleWebDAVClient($url, $username, $password);
    }

    public function __destruct()
    {
    }

    /** 确保远端目录存在（逐级 MKCOL，含所有父级）。已存在视为成功。 */
    public function ensureRemoteDir(string $path): bool
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return true;
        }
        if (isset($this->ensuredDirs[$path])) {
            return $this->ensuredDirs[$path];
        }

        $current = '';
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return false;
            }
            $current .= '/' . $part;
            if (isset($this->ensuredDirs[$current])) {
                if (!$this->ensuredDirs[$current]) {
                    return false;
                }
                continue;
            }
            if (!$this->client->mkdir($current)) {
                $this->ensuredDirs[$current] = false;
                return false;
            }
            $this->ensuredDirs[$current] = true;
        }

        $this->ensuredDirs[$path] = true;
        return true;
    }

    /** Readest 固定布局：Readest/ 与 Readest/books/。 */
    public function ensureLibraryDirs(): bool
    {
        return $this->ensureRemoteDir($this->path)
            && $this->ensureRemoteDir(ReadestLayout::booksDir());
    }

    /** 规范化本地书籍相对路径（本地主键，不是远端路径）。 */
    public function normalizeBookPath(string $filename): string
    {
        $filename = trim(str_replace(['\\', '%'], ['/', '-'], $filename), '/');
        if ($filename === '') {
            return '';
        }

        $parts = [];
        foreach (explode('/', $filename) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return '';
            }
            $parts[] = $part;
        }
        if ($parts === []) {
            return '';
        }
        if (count($parts) > 2) {
            $parts = array_slice($parts, -2);
        }
        return implode('/', $parts);
    }

    /** Readest 远端身份（hash 目录名）。 */
    public function hashFor(string $filename): string
    {
        $book = $this->resolveBook($filename);
        if ($book !== null && $book->hash !== '') {
            return $book->hash;
        }
        return ReadestLayout::hashFromFilename($this->normalizeBookPath($filename));
    }

    /** 远端 sidecar 键现在就是 Readest 的 hash。 */
    public function sidecarKey(string $filename): string
    {
        return $this->hashFor($filename);
    }

    /**
     * @deprecated 用 sidecarKey
     */
    public function normalizeFilename(string $filename): string
    {
        return $this->sidecarKey($filename);
    }

    /** 书籍文件在 Readest hash 目录中的绝对路径。 */
    public function bookRemotePath(string $filename, string $hash = ''): string
    {
        $book = $this->resolveBook($filename);
        $hash = $hash !== '' ? $hash : ($book->hash ?? '');
        if ($hash === '') {
            $hash = ReadestLayout::hashFromFilename($this->normalizeBookPath($filename));
        }
        $baseName = basename($this->normalizeBookPath($filename));
        // Readest 用 sourceTitle（原文件名去后缀）作为 hash 目录里的显示名。
        $sourceTitle = preg_replace('/\.[^.]+$/', '', $baseName) ?: $baseName;
        $format = $book !== null ? ReadestLayout::formatFor($book->filename)
            : ReadestLayout::formatFor($filename);
        return ReadestLayout::bookFile($hash, $sourceTitle, $format);
    }

    public function downloadUrlFor(string $filename, string $hash = ''): string
    {
        $path = $this->bookRemotePath($filename, $hash);
        return $path === '' ? '' : '[WebDav]' . $path;
    }

    /** 从 [WebDav] 路径中取出 Readest hash（用于远端条目反查本地书）。 */
    public function relPathFromDownloadUrl(string $downloadUrl): string
    {
        $prefix = '[WebDav]' . ReadestLayout::booksDir() . '/';
        if (!str_starts_with($downloadUrl, $prefix)) {
            return '';
        }
        $hash = explode('/', substr($downloadUrl, strlen($prefix)))[0] ?? '';
        return preg_match('/^[0-9a-f]{32}$/', $hash) === 1 ? $hash : '';
    }

    /** Readest 不使用 Moon 的 devices.id 标记文件，保留空实现兼容旧调用。 */
    public function touchDeviceMarker(string $name): bool
    {
        return true;
    }

    private function resolveBook(string $filename): ?BookModel
    {
        $dao = BookDao::getInstance();
        $book = $dao->getByFileName($filename);
        return $book ?? $dao->getByBasename(basename($this->normalizeBookPath($filename)));
    }

    public function getClient(): SimpleWebDAVClient
    {
        return $this->client;
    }
}
