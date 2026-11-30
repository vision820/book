<?php

declare(strict_types=1);

namespace app\utils\BookManager;

use app\utils\ReadestLayout;
use nova\framework\core\File;

/**
 * 阅读进度：Readest <hash>/config.json。
 *
 * 版本权威优先取 config.json 的 updatedAt（毫秒），mtime 仅作兜底。
 */
class ProgressManager extends BaseManager
{
    private string $progress;

    public function __construct()
    {
        parent::__construct();
        $this->progress = $this->runtime . "progress" . DS;
        File::mkDir($this->progress);
    }

    /** 下载指定书的 config.json，返回原始 JSON 文本。 */
    public function getProgressText(string $filename): string
    {
        $hash = $this->sidecarKey($filename);
        if ($hash === '') {
            return '';
        }

        $localPath = $this->progress . $hash . '.json';
        if ($this->client->download(ReadestLayout::configJson($hash), $localPath)) {
            return (string)file_get_contents($localPath);
        }
        return '';
    }

    /** config.json 的修改时间（秒）。 */
    public function getProgressMtime(string $filename): ?int
    {
        try {
            $info = $this->client->getResourceInfo(ReadestLayout::configJson($this->sidecarKey($filename)));
        } catch (\Throwable $e) {
            return null;
        }
        $mtime = $info['mtime'] ?? 0;
        return $mtime > 0 ? (int)$mtime : null;
    }

    /** 写入 config.json。 */
    public function uploadProgressText(string $filename, string $payload): bool
    {
        $hash = $this->sidecarKey($filename);
        if ($hash === '' || trim($payload) === '') {
            return false;
        }
        if (!$this->ensureRemoteDir(ReadestLayout::bookDir($hash))) {
            return false;
        }
        $localPath = $this->progress . $hash . '.json';
        File::write($localPath, $payload);
        return $this->client->upload($localPath, ReadestLayout::configJson($hash));
    }

    /**
     * 列出所有书的 config.json 版本。
     *
     * @return array<string,int>|null hash => mtime(秒)，null = 不可达
     */
    public function listRemoteProgress(): ?array
    {
        try {
            $dirs = $this->client->listDir(ReadestLayout::booksDir());
        } catch (\Throwable $e) {
            return null;
        }

        $result = [];
        foreach ($dirs as $dir) {
            $hash = (string)($dir['name'] ?? '');
            if (empty($dir['is_dir']) || preg_match('/^[0-9a-f]{32}$/', $hash) !== 1) {
                continue;
            }
            try {
                $info = $this->client->getResourceInfo(ReadestLayout::configJson($hash));
            } catch (\Throwable $e) {
                continue;
            }
            $mtime = $info['mtime'] ?? 0;
            if ($mtime > 0) {
                $result[$hash] = (int)$mtime;
            }
        }
        return $result;
    }

    /** Readest 按 hash 定位，改名不会改变 config.json 位置。 */
    public function moveProgress(string $from, string $to): bool
    {
        return true;
    }

    public function deleteProgress(string $filename): bool
    {
        return $this->client->delete(ReadestLayout::configJson($this->sidecarKey($filename)));
    }
}
