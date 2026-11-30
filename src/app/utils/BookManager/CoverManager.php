<?php

declare(strict_types=1);

namespace app\utils\BookManager;

use app\utils\Douban;
use app\utils\ReadestLayout;
use nova\framework\core\Context;
use nova\framework\core\File;

/**
 * 封面：<root>/Readest/books/<hash>/cover.png。
 */
class CoverManager extends BaseManager
{
    /** 远端没有封面时，多久之内不再重复向 WebDAV 求证（秒）。 */
    private const MISS_TTL = 3600;

    public function deleteCover(string $filename): bool
    {
        $this->dropCache($filename);
        return $this->client->delete($this->remotePath($filename));
    }

    public function uploadCover(string $file, string $filename): bool
    {
        if (str_starts_with($file, 'http')) {
            $file = Douban::download($file);
        }
        if ($file === '') {
            return false;
        }
        $hash = $this->sidecarKey($filename);
        if ($hash === '' || !$this->ensureRemoteDir(ReadestLayout::bookDir($hash))) {
            return false;
        }
        if (!$this->client->upload($file, $this->remotePath($filename))) {
            return false;
        }
        $this->dropCache($filename);
        return true;
    }

    /**
     * 不变量：缓存目录里只允许存在合法图片文件。
     * download() 失败会留下 0 字节文件，所以以内容是否为图片判定命中。
     */
    public function getCover(string $filename): string
    {
        $file = $this->cacheFile($filename);
        if ($this->isImageFile($file)) {
            return $file;
        }

        $cache = Context::instance()->cache;
        $missKey = $this->missKey($filename);
        if ($cache->get($missKey)) {
            return '';
        }

        $this->client->download($this->remotePath($filename), $file);
        if ($this->isImageFile($file)) {
            return $file;
        }

        File::del($file);
        $cache->set($missKey, true, self::MISS_TTL);
        return '';
    }

    private function dropCache(string $filename): void
    {
        File::del($this->cacheFile($filename));
        Context::instance()->cache->delete($this->missKey($filename));
    }

    private function missKey(string $filename): string
    {
        return 'cover.miss/' . $this->sidecarKey($filename);
    }

    /** Readest 按 hash 定位，改名不会改变封面位置。 */
    public function moveCover(string $from, string $to, bool $overwrite = false): bool
    {
        return true;
    }

    private function remotePath(string $filename): string
    {
        return ReadestLayout::cover($this->sidecarKey($filename));
    }

    private function cacheFile(string $filename): string
    {
        $path = RUNTIME_PATH . DS . "images" . DS;
        File::mkdir($path);
        return $path . $this->sidecarKey($filename) . ".png";
    }

    /** 纯文件头签名判断，避免额外扩展依赖。 */
    private function isImageFile(string $file): bool
    {
        if (!File::exists($file)) {
            return false;
        }
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return false;
        }
        $header = (string)fread($fp, 12);
        fclose($fp);

        if (strncmp($header, "\xFF\xD8\xFF", 3) === 0) return true;      // JPEG
        if (strncmp($header, "\x89PNG\r\n\x1A\n", 8) === 0) return true; // PNG
        if (strncmp($header, 'GIF87a', 6) === 0 || strncmp($header, 'GIF89a', 6) === 0) return true;
        if (strncmp($header, 'RIFF', 4) === 0 && substr($header, 8, 4) === 'WEBP') return true;
        if (strncmp($header, 'BM', 2) === 0) return true;
        if (strncmp($header, "\x00\x00\x01\x00", 4) === 0) return true;
        if (strncmp($header, "II\x2A\x00", 4) === 0 || strncmp($header, "MM\x00\x2A", 4) === 0) return true;
        return false;
    }
}
