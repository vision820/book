<?php

declare(strict_types=1);

namespace app\utils\BookManager;

use app\utils\ReadestLayout;
use nova\framework\core\File;

/**
 * Readest 注解不在独立 sidecar 里，而是随进度写在 <hash>/config.json 的
 * booknotes 字段。本类保留原接口名，改为下载/列举 config.json。
 */
class AnnotationManager extends BaseManager
{
    private string $localDir;

    public function __construct()
    {
        parent::__construct();
        $this->localDir = $this->runtime . 'annotations' . DS;
        File::mkDir($this->localDir);
    }

    /**
     * 列出所有书的 config.json mtime（秒）。key 为 Readest hash。
     *
     * @return array<string,int>|null
     */
    public function listRemoteAnnotations(): ?array
    {
        try {
            $dirs = $this->client->listDir(ReadestLayout::booksDir());
        } catch (\Throwable $e) {
            return null;
        }
        $map = [];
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
            $mtime = (int)($info['mtime'] ?? 0);
            if ($mtime > 0) {
                $map[$hash] = $mtime;
            }
        }
        return $map;
    }

    /** 下载 config.json 原文。 */
    public function getAnnotationBytes(string $filename): string
    {
        $hash = $this->sidecarKey($filename);
        if ($hash === '') {
            return '';
        }
        $localPath = $this->localDir . $hash . '.json';
        if ($this->client->download(ReadestLayout::configJson($hash), $localPath)) {
            $bytes = @file_get_contents($localPath);
            return is_string($bytes) ? $bytes : '';
        }
        return '';
    }

    /** Readest 按 hash 定位，改名不需要移动任何文件。 */
    public function moveAnnotation(string $from, string $to, bool $overwrite = false): bool
    {
        return true;
    }

    /** 注解随 config.json 一起管理，不单独删除。 */
    public function deleteAnnotation(string $filename): void
    {
    }
}
