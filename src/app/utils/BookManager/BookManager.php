<?php

declare(strict_types=1);

namespace app\utils\BookManager;

use app\database\model\BookModel;
use app\utils\ReadestFormat;
use app\utils\ReadestLayout;
use nova\framework\core\File;
use nova\framework\core\Logger;

/**
 * 远端书库读写：Readest/books/<hash>/ 与 Readest/library.json。
 */
class BookManager extends BaseManager
{
    /**
     * @param  BookModel[] $books
     */
    public function updateBookList(array $books): bool
    {
        if (!$this->ensureRemoteDir(ReadestLayout::base())) {
            return false;
        }
        $hashes = [];
        foreach ($books as $book) {
            if ($book instanceof BookModel && ReadestLayout::ensureHash($book) !== '') {
                $hashes[] = $book->hash;
            }
        }
        $local = $this->runtime . 'library.json';
        File::write($local, ReadestFormat::buildLibrary(
            $books,
            (int)(microtime(true) * 1000),
            $hashes
        ));
        return $this->client->upload($local, ReadestLayout::libraryJson());
    }

    public function deleteBook(string $filename): bool
    {
        $hash = $this->sidecarKey($filename);
        if ($hash === '') {
            return false;
        }
        return $this->deleteBookDir($hash);
    }

    /** 删除一个 Readest hash 目录（先删文件再删空目录）。 */
    public function deleteBookDir(string $hash): bool
    {
        $dir = ReadestLayout::bookDir($hash);
        try {
            $files = $this->client->listDir($dir);
            foreach ($files as $file) {
                $name = (string)($file['name'] ?? '');
                if ($name === '' || !empty($file['is_dir'])) {
                    continue;
                }
                $this->client->delete($dir . '/' . $name);
            }
            return $this->client->delete($dir);
        } catch (\Throwable $e) {
            Logger::warning('[BookManager] 删除目录失败 ' . $dir . ': ' . $e->getMessage());
            return false;
        }
    }

    public function uploadBook(string $file, string $filename): bool
    {
        $path = $this->bookRemotePath($filename);
        if ($path === '') {
            return false;
        }
        if (!$this->ensureRemoteDir(dirname($path))) {
            return false;
        }
        return $this->client->upload($file, $path);
    }

    public function downloadBook(string $filename, string $localPath): bool
    {
        $path = $this->bookRemotePath($filename);
        if ($path === '') {
            return false;
        }
        File::mkDir(dirname($localPath));
        return $this->client->download($path, $localPath);
    }

    public function bookExists(string $filename, string $hash = ''): bool
    {
        $path = $this->bookRemotePath($filename, $hash);
        if ($path === '') {
            return false;
        }
        try {
            $this->client->getResourceInfo($path);
            return true;
        } catch (\RuntimeException $exception) {
            return false;
        }
    }

    /** 书籍改名：同一个 hash 目录内移动文件，目录名不动。 */
    public function moveBook(string $from, string $to, bool $overwrite = false): bool
    {
        // 改名时 DB 尚未更新，目标文件名不能用它去查 hash；必须沿用源书的 hash。
        $hash = $this->hashFor($from);
        if ($hash === '') {
            return false;
        }
        $src = $this->bookRemotePath($from, $hash);
        $dst = $this->bookRemotePath($to, $hash);
        if ($src === '' || $dst === '') {
            return false;
        }
        if ($src === $dst) {
            return true;
        }
        if (!$this->ensureRemoteDir(dirname($dst))) {
            Logger::warning("[BookManager] ensureRemoteDir failed: " . dirname($dst));
            return false;
        }
        return $this->client->move($src, $dst, $overwrite);
    }

    /**
     * 列出远端 Readest books/ 目录里的书目。
     *
     * @return array<string,array{hash:string,file:string}>|null null = 不可达
     */
    public function listRemoteBooks(): ?array
    {
        if (!$this->ensureRemoteDir(ReadestLayout::booksDir())) {
            return null;
        }
        try {
            $dirs = $this->client->listDir(ReadestLayout::booksDir());
        } catch (\Throwable $e) {
            return null;
        }

        $books = [];
        foreach ($dirs as $dir) {
            $hash = (string)($dir['name'] ?? '');
            if (empty($dir['is_dir']) || preg_match('/^[0-9a-f]{32}$/', $hash) !== 1) {
                continue;
            }
            try {
                $files = $this->client->listDir(ReadestLayout::bookDir($hash));
            } catch (\Throwable $e) {
                return null;
            }
            foreach ($files as $file) {
                $name = (string)($file['name'] ?? '');
                if ($name === '' || !empty($file['is_dir']) || str_starts_with($name, '.')) {
                    continue;
                }
                if (in_array(strtolower($name), ['config.json', 'cover.png', 'library.json'], true)) {
                    continue;
                }
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if ($ext === '') {
                    continue;
                }
                $books[$hash] = ['hash' => $hash, 'file' => $name];
                break;
            }
        }
        return $books;
    }

    /** @return array<string>|null */
    public function listRemoteFilenames(): ?array
    {
        $books = $this->listRemoteBooks();
        if ($books === null) {
            return null;
        }
        $names = [];
        foreach ($books as $book) {
            $names[] = $book['hash'] . '/' . $book['file'];
        }
        return $names;
    }

    /**
     * 下载并解析 Readest library.json。
     * 返回 null 表示无法获取/内容损坏，与「远端确实没有书目」严格区分。
     *
     * @return array<string,mixed>|null
     */
    public function list(): ?array
    {
        $local = $this->runtime . 'library.json';
        if (!$this->client->download(ReadestLayout::libraryJson(), $local)) {
            return null;
        }
        $raw = (string)file_get_contents($local);
        $index = ReadestFormat::parseLibrary($raw);
        return $index;
    }

    /** library.json 的最后修改时间（秒），不存在或不可达返回 null。 */
    public function getBookListMtime(): ?int
    {
        try {
            $info = $this->client->getResourceInfo(ReadestLayout::libraryJson());
        } catch (\Throwable $e) {
            return null;
        }
        $mtime = $info['mtime'] ?? 0;
        return $mtime > 0 ? (int)$mtime : null;
    }

    public function delete(string $filename)
    {
        // Readest 把书、封面、config.json 都放在同一个 hash 目录里，删目录即可。
        BookManager::getInstance()->deleteBook($filename);
    }
}
