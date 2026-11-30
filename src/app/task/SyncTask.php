<?php

declare(strict_types=1);

namespace app\task;

use app\database\dao\AnnotationDao;
use app\database\dao\BookDao;
use app\database\dao\ReadingProgressDao;
use app\database\model\BookModel;
use app\database\model\ReadingProgressModel;
use app\utils\BookManager\AnnotationManager;
use app\utils\BookManager\BookManager;
use app\utils\BookManager\CoverManager;
use app\utils\BookManager\ProgressManager;
use app\utils\BookOrganizer\Parser;
use app\utils\Douban;
use app\utils\ReadestFormat;
use app\utils\ReadestLayout;
use app\utils\WereadSearch;
use nova\framework\core\Context;
use nova\framework\core\File;
use nova\framework\core\Logger;
use nova\plugin\corn\schedule\TaskerAbstract;
use nova\plugin\task\TaskLogger;
use Throwable;

use function nova\framework\config;

/**
 * 书库增量同步任务（Readest WebDAV ↔ 本地数据库）。
 *
 * - 远端布局：<root>/Readest/library.json + books/<hash>/{书文件,cover.png,config.json}
 * - 删除传播以远端实际 hash 目录为权威；目录列举失败时整体中止，绝不误删。
 * - 元数据 last-write-wins：本地 update_at > 上次同步时间则本地为准。
 * - 进度版本优先 config.config.updatedAt（信封/mtime 兜底）；注解取 booknotes（单向拉取）。
 * - 首次运行会把旧静读天下 Apps/Books 布局的书一次性迁到 Readest 布局。
 */
class SyncTask extends TaskerAbstract
{
    private const STATE_LAST_MS = 'book.sync.last_ms';
    private const STATE_META_MTIME = 'book.sync.meta_mtime';
    private const STATE_AN_HASHES = 'book.sync.an_hashes';
    private const FLAG_LEGACY_MIGRATED = 'migrate.readest_layout.v1';

    public function getTimeOut(): int
    {
        return 600;
    }

    public function onStart(): void
    {
        TaskLogger::log('SyncTask onStart 进入');
        $cache = Context::instance()->cache;
        $lastMs = (int)$cache->get(self::STATE_LAST_MS, 0);
        $savedMetaMtime = (int)$cache->get(self::STATE_META_MTIME, 0);
        $nowMs = time() * 1000;
        TaskLogger::log(sprintf(
            '增量基准：nowMs=%d，lastMs(上传水位)=%d，meta水位=%d',
            $nowMs, $lastMs, $savedMetaMtime
        ));

        $bookManager = BookManager::getInstance();
        TaskLogger::log('检查并创建 Readest 远端目录…');
        if (!$bookManager->ensureLibraryDirs()) {
            Logger::warning('[SyncTask] 无法创建 Readest 远端目录，跳过本次同步');
            TaskLogger::log('无法创建 Readest 远端目录，跳过本次同步', 'warn');
            $cache->set('sync-books', 'complete');
            return;
        }

        // 老布局一次性迁移（保留已有书、封面、进度）。
        $this->migrateLegacy($bookManager, $cache);

        TaskLogger::log('列举远端 Readest/books…');
        $remoteBooks = $bookManager->listRemoteBooks();
        if ($remoteBooks === null) {
            Logger::warning('[SyncTask] 无法列出远端书目，跳过本次同步以避免误删');
            TaskLogger::log('无法列出远端书目，跳过本次同步以避免误删', 'warn');
            $cache->set('sync-books', 'complete');
            return;
        }

        TaskLogger::log('读取远端 library.json mtime…');
        $metaMtime = $bookManager->getBookListMtime();
        $remoteMetaChanged = $metaMtime !== null && $metaMtime > $savedMetaMtime;
        TaskLogger::log(sprintf(
            '远端 library.json mtime=%s，水位=%d → 远端书目变化=%s',
            $metaMtime === null ? 'null(不可达)' : (string)$metaMtime,
            $savedMetaMtime,
            $remoteMetaChanged ? '是' : '否'
        ));

        /** @var BookModel[] $localBooks */
        $localBooks = BookDao::getInstance()->select()->commit();
        $localMap = [];
        foreach ($localBooks as $book) {
            $localMap[$book->filename] = $book;
        }

        // 远端条目只有 hash 是权威身份，下载 library.json 用于补全本地缺失的 hash/元数据。
        $missing = false;
        foreach ($remoteBooks as $hash => $_) {
            $found = false;
            foreach ($localMap as $book) {
                if ($book->hash === $hash) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missing = true;
                break;
            }
        }
        $needMeta = $remoteMetaChanged || $missing;
        $index = null;
        if ($needMeta) {
            TaskLogger::log('下载远端 library.json 做元数据比对…');
            $index = $bookManager->list();
            if ($index === null) {
                TaskLogger::log('无法下载远端书架索引，跳过元数据比对（不影响裸文件补全）', 'warn');
            }
        }
        $metaByHash = $index !== null ? ReadestFormat::libraryHashes($index) : [];
        $metaByFilename = [];
        foreach ($metaByHash as $entry) {
            $filename = $this->entryFilename($entry);
            if ($filename !== '') {
                $metaByFilename[$filename] = $entry;
                $metaByFilename[basename($filename)] = $entry;
            }
        }

        // 补齐本地 hash 并建立 hash → filename 映射。
        $hashToFilename = [];
        foreach ($localMap as $filename => $book) {
            if ($book->hash === '') {
                $entry = $metaByFilename[$filename] ?? $metaByFilename[basename($filename)] ?? null;
                if ($entry !== null && ($entry['hash'] ?? '') !== '') {
                    $book->hash = (string)$entry['hash'];
                    BookDao::getInstance()->updateModel($book);
                }
            }
            if ($book->hash !== '') {
                $hashToFilename[$book->hash] = $filename;
            }
        }

        $dirty = false;
        $allowDelete = !(empty($remoteBooks) && !empty($localMap));
        if (!$allowDelete) {
            Logger::warning('[SyncTask] 远端书目为空而本地非空，跳过删除传播');
        }

        $deleted = 0;
        if ($allowDelete) {
            foreach ($localMap as $filename => $book) {
                // hash 还没算出来的本地书不删，留到下一轮迁移完成再判定。
                if ($book->hash === '' || isset($remoteBooks[$book->hash])) {
                    continue;
                }
                TaskLogger::log('删除本地（远端已移除）：' . $filename);
                $this->deleteLocal($book);
                unset($localMap[$filename], $hashToFilename[$book->hash]);
                $dirty = true;
                $deleted++;
            }
        }
        TaskLogger::log('删除本地 ' . $deleted . ' 本（远端已移除）');

        // 远端 → 本地：以远端 hash 目录驱动。
        $pulled = 0;
        $bare = 0;
        foreach ($remoteBooks as $hash => $info) {
            $entry = $metaByHash[$hash] ?? null;
            $local = isset($hashToFilename[$hash]) ? ($localMap[$hashToFilename[$hash]] ?? null) : null;
            $filename = $local !== null
                ? $local->filename
                : ($entry !== null ? $this->entryFilename($entry) : (string)($info['file'] ?? ''));
            if ($filename === '') {
                continue;
            }

            if ($local === null) {
                if ($entry !== null) {
                    $localMap[$filename] = $this->pullRemote($filename, $hash, $entry);
                    $pulled++;
                } else {
                    $localMap[$filename] = $this->pullBare($filename, $hash);
                    $bare++;
                }
                $hashToFilename[$hash] = $filename;
                $dirty = true;
            } elseif ($remoteMetaChanged && $entry !== null && $local->update_at <= $lastMs) {
                $localMap[$filename] = $this->pullRemote($filename, $hash, $entry, $local);
                $dirty = true;
                $pulled++;
            }
        }
        TaskLogger::log('从远端拉取/更新 ' . $pulled . ' 本，裸文件补全 ' . $bare . ' 本');

        if (!$dirty) {
            foreach ($localMap as $book) {
                if ($book->update_at > $lastMs) {
                    $dirty = true;
                    break;
                }
            }
        }

        TaskLogger::log('同步阅读进度…');
        [$progressDown, $progressUp, $finishedMarked] = $this->syncProgress($localMap, $hashToFilename, $lastMs);
        TaskLogger::log(sprintf(
            '进度：下载 %d 条，上传 %d 条，≥99%% 标记已读 %d 本',
            $progressDown, $progressUp, $finishedMarked
        ));
        if ($finishedMarked > 0) {
            $dirty = true;
        }

        TaskLogger::log('同步 Readest 注解(config.json booknotes)…');
        $anSynced = $this->syncReadestAnnotations($localMap, $hashToFilename);
        TaskLogger::log(sprintf('注解：更新 %d 本（含清空）', $anSynced));

        $this->upgradeWereadCovers($localMap, $cache);

        TaskLogger::log('检查封面补传…');
        $covers = $this->syncCovers($localMap, $cache);
        TaskLogger::log('封面补传 ' . $covers . ' 张');

        $writeOk = true;
        if ($dirty || $remoteMetaChanged) {
            TaskLogger::log('回写 library.json（' . count($localMap) . ' 条）');
            try {
                $writeOk = $bookManager->updateBookList(array_values($localMap));
            } catch (Throwable $e) {
                $writeOk = false;
                Logger::error('[SyncTask] 回写 library.json 失败: ' . $e->getMessage());
                TaskLogger::log('回写 library.json 失败: ' . $e->getMessage(), 'error');
            }
            if (!$writeOk) {
                TaskLogger::log('回写未成功，保留本地变更，下次重试', 'warn');
            }
        } else {
            TaskLogger::log('无变化，跳过回写');
        }

        if (!$writeOk) {
            TaskLogger::log('回写未成功，本轮不推进水位（下次重试）', 'warn');
            return;
        }
        $cache->set(self::STATE_LAST_MS, $nowMs, 0);
        if ($dirty || $remoteMetaChanged) {
            $newMeta = $bookManager->getBookListMtime();
            $cache->set(self::STATE_META_MTIME, $newMeta ?? $metaMtime ?? 0, 0);
        } else {
            $cache->set(self::STATE_META_MTIME, $metaMtime ?? $savedMetaMtime, 0);
        }
    }

    private function deleteLocal(BookModel $book): void
    {
        BookDao::getInstance()->deleteById($book->id);
        ReadingProgressDao::getInstance()->delete()->where(['filename' => $book->filename])->commit();
        AnnotationDao::getInstance()->deleteByFilename($book->filename);
    }

    /** library.json 条目 → 本地 filename（本地库主键）。 */
    private function entryFilename(array $entry): string
    {
        $original = (string)($entry['originalFilename'] ?? '');
        if ($original !== '') {
            return $original;
        }
        $title = (string)($entry['sourceTitle'] ?? $entry['title'] ?? '');
        $ext = ReadestLayout::extForFormat((string)($entry['format'] ?? 'EPUB'));
        return $title !== '' ? $title . '.' . $ext : '';
    }

    private function pullRemote(string $filename, string $hash, array $entry, ?BookModel $local = null): BookModel
    {
        $book = ReadestFormat::bookFromEntry($entry, $local);
        $book->filename = $filename;
        $book->hash = $hash;
        if ($book->downloadUrl === '' || str_starts_with($book->downloadUrl, '[WebDav]')) {
            $book->downloadUrl = BookManager::getInstance()->downloadUrlFor($filename, $hash);
        }
        if ($local !== null && $local->coverUrl !== '') {
            $book->coverUrl = $local->coverUrl;
        }
        BookDao::getInstance()->applyCategoryHidden($book);
        $book->update_at = 0;
        BookDao::getInstance()->insertModel($book, true);
        return $book;
    }

    private function pullBare(string $filename, string $hash): BookModel
    {
        $book = new BookModel();
        $book->filename = $filename;
        $book->hash = $hash;
        $book->bookName = preg_replace('/\.[^.]+$/', '', basename($filename)) ?: basename($filename);
        $book->downloadUrl = BookManager::getInstance()->downloadUrlFor($filename, $hash);
        $book->update_at = 0;
        BookDao::getInstance()->insertModel($book, true);
        return $book;
    }

    /**
     * 进度双向同步。版本权威是 config.config.updatedAt（信封/mtime 仅兜底）：
     * 远端版本 > 本地 timestamp 即拉取；本地 timestamp 更新即回写。
     *
     * @param  BookModel[]              $localMap
     * @param  array<string,string>     $hashToFilename
     * @return array{0:int,1:int,2:int}
     */
    private function syncProgress(array $localMap, array $hashToFilename, int $lastMs): array
    {
        $progressManager = ProgressManager::getInstance();
        TaskLogger::log('列举远端 config.json…');
        $remoteVer = $progressManager->listRemoteProgress();
        if ($remoteVer === null) {
            TaskLogger::log('无法列出远端进度（网络/认证失败），本轮跳过进度下载', 'warn');
            $remoteVer = [];
        } else {
            TaskLogger::log('远端进度 ' . count($remoteVer) . ' 个');
        }

        $down = 0;
        $up = 0;
        foreach ($remoteVer as $hash => $mtimeSec) {
            $filename = $hashToFilename[$hash] ?? null;
            if ($filename === null) {
                continue;
            }
            $raw = $progressManager->getProgressText($filename);
            $payload = ReadestFormat::parseConfig($raw);
            if ($payload === null) {
                continue;
            }
            // Readest 按 config.config.updatedAt 做 LWW；信封/mtime 只作兜底。
            $configMs = (int)($payload['config']['updatedAt'] ?? 0);
            $envelopeMs = (int)($payload['updatedAt'] ?? 0);
            $mtimeMs = $mtimeSec > 0 ? $mtimeSec * 1000 : 0;
            $remoteVerMs = $configMs > 0 ? $configMs : ($envelopeMs > 0 ? $envelopeMs : $mtimeMs);
            $remoteVer[$hash] = $remoteVerMs;
            $local = ReadingProgressDao::getInstance()->getByFilename($filename);
            if ($remoteVerMs <= ($local === null ? 0 : $local->timestamp)) {
                continue;
            }
            $remote = ReadestFormat::progressFromConfig($payload, $filename);
            if ($remote === null) {
                continue;
            }
            $remote->timestamp = $remoteVerMs;
            if ($local !== null && $local->id > 0) {
                $remote->id = $local->id;
            }
            ReadingProgressDao::getInstance()->insertModel($remote, true);
            $down++;
        }

        foreach (ReadingProgressDao::getInstance()->getUpdatedSince($lastMs) as $p) {
            $book = $localMap[$p->filename] ?? null;
            if ($book === null || $book->hash === '' || !isset($hashToFilename[$book->hash])) {
                continue;
            }
            $remoteVerMs = (int)($remoteVer[$book->hash] ?? 0);
            if ($p->timestamp <= $remoteVerMs) {
                continue;
            }
            $existing = ReadestFormat::parseConfig($progressManager->getProgressText($p->filename)) ?? [];
            $payload = ReadestFormat::buildConfig(
                $p,
                $book->hash,
                $progressManager->deviceId,
                ReadestFormat::bookMetaHash($book),
                $existing
            );
            if ($progressManager->uploadProgressText($p->filename, $payload)) {
                $up++;
            } else {
                TaskLogger::log('  上传进度失败：' . $p->filename, 'warn');
            }
        }

        $marked = 0;
        foreach (ReadingProgressDao::getInstance()->getByFilenames(array_keys($localMap)) as $p) {
            $updated = BookDao::getInstance()->markFinishedByProgress(
                $p->filename, $p->percent, $localMap[$p->filename] ?? null
            );
            if ($updated !== null) {
                $localMap[$p->filename] = $updated;
                $marked++;
            }
        }
        return [$down, $up, $marked];
    }

    /**
     * Readest booknotes 单向同步：config.json → annotation 表（device_id=readest）。
     *
     * @param  BookModel[]          $localMap
     * @param  array<string,string> $hashToFilename
     */
    private function syncReadestAnnotations(array $localMap, array $hashToFilename): int
    {
        $cache = Context::instance()->cache;
        $hashes = $cache->get(self::STATE_AN_HASHES, []);
        if (!is_array($hashes)) {
            $hashes = [];
        }
        $dao = AnnotationDao::getInstance();
        $changed = 0;

        foreach ($hashToFilename as $hash => $filename) {
            $raw = AnnotationManager::getInstance()->getAnnotationBytes($filename);
            $payload = ReadestFormat::parseConfig($raw);
            if ($payload === null) {
                if (isset($hashes[$hash])) {
                    $dao->replaceSnapshot($filename, ReadestFormat::ANNOTATION_DEVICE, []);
                    unset($hashes[$hash]);
                    $changed++;
                }
                continue;
            }
            $notes = $payload['booknotes'] ?? [];
            $fingerprint = hash('sha256', (string)json_encode($notes));
            if (($hashes[$hash] ?? '') === $fingerprint) {
                continue;
            }
            $models = ReadestFormat::annotationsFromConfig($payload, $filename);
            $dao->replaceSnapshot($filename, ReadestFormat::ANNOTATION_DEVICE, $models);
            $hashes[$hash] = $fingerprint;
            $changed++;
        }

        foreach (array_keys($hashes) as $hash) {
            if (!isset($hashToFilename[$hash])) {
                unset($hashes[$hash]);
            }
        }
        $cache->set(self::STATE_AN_HASHES, $hashes);
        return $changed;
    }

    /**
     * 一次性迁移：把旧静读天下 Apps/Books 布局的书搬到 Readest/books/<hash>/。
     * 只处理本地还没 hash 的书；失败的书保留原状，不参与本轮删除判定。
     */
    private function migrateLegacy(BookManager $bookManager, $cache): void
    {
        if ($cache->get(self::FLAG_LEGACY_MIGRATED)) {
            return;
        }
        $legacy = trim(str_replace('\\', '/', (string)(config('webdav.legacyPath') ?? '/Apps/Books')), '/');
        if ($legacy === '') {
            $cache->set(self::FLAG_LEGACY_MIGRATED, true, 0);
            return;
        }
        $client = $bookManager->getClient();
        $tmpDir = RUNTIME_PATH . DS . 'books' . DS . 'migrate' . DS;
        File::mkDir($tmpDir);
        $migrated = 0;

        foreach (BookDao::getInstance()->select()->commit() as $book) {
            if ($book->hash !== '') {
                continue;
            }
            $rel = $bookManager->normalizeBookPath($book->filename);
            if ($rel === '') {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION)) ?: 'epub';
            $tmp = $tmpDir . md5($rel) . '.' . $ext;
            try {
                if (!$client->download('/' . $legacy . '/' . $rel, $tmp)) {
                    continue;
                }
                $hash = ReadestLayout::partialMd5($tmp);
                $book->hash = $hash;
                $book->metaHash = ReadestLayout::metaHashForBook($book, Parser::epubMeta($tmp, $book->filename));
                $book->downloadUrl = $bookManager->downloadUrlFor($book->filename, $hash);
                BookDao::getInstance()->updateModel($book);
                $bookManager->uploadBook($tmp, $book->filename);

                $base = basename($rel);
                $cover = $tmpDir . md5($rel) . '-cover.png';
                if ($client->download('/' . $legacy . '/.Moon+/Cover/' . $base . '_2.png', $cover)) {
                    CoverManager::getInstance()->uploadCover($cover, $book->filename);
                }
                $po = $tmpDir . md5($rel) . '.po';
                if ($client->download('/' . $legacy . '/.Moon+/Cache/' . $base . '.po', $po)) {
                    $text = (string)file_get_contents($po);
                    $progress = ReadingProgressModel::fromString($text);
                    $progress->filename = $book->filename;
                    $progress->timestamp = (int)(microtime(true) * 1000);
                    ProgressManager::getInstance()->uploadProgressText(
                        $book->filename,
                        ReadestFormat::buildConfig(
                            $progress,
                            $hash,
                            $bookManager->deviceId,
                            ReadestFormat::bookMetaHash($book)
                        )
                    );
                }
                $migrated++;
                TaskLogger::log('迁移到 Readest 布局：' . $book->filename . ' → ' . $hash);
            } catch (Throwable $e) {
                Logger::warning('[SyncTask] 迁移失败 ' . $book->filename . ': ' . $e->getMessage());
            }
        }
        $cache->set(self::FLAG_LEGACY_MIGRATED, true, 0);
        TaskLogger::log('旧布局迁移完成 ' . $migrated . ' 本');
    }

    private function upgradeWereadCovers(array $localMap, $cache): void
    {
        $flag = 'migrate.weread_cover_t9.v1';
        if ($cache->get($flag)) {
            return;
        }
        $upgraded = 0;
        foreach ($localMap as $book) {
            if (!str_contains($book->coverUrl, 'cdn.weread.qq.com/')) {
                continue;
            }
            $hd = WereadSearch::hdCoverUrl($book->coverUrl);
            if ($hd === $book->coverUrl) {
                continue;
            }
            try {
                $book->coverUrl = $hd;
                if (BookDao::getInstance()->updateModel($book)) {
                    $cache->set("coverUrl/{$hd}", true);
                    $upgraded++;
                }
            } catch (Throwable $e) {
                Logger::warning('[SyncTask] 微信读书封面升级失败 ' . $book->filename . ': ' . $e->getMessage());
            }
        }
        $cache->set($flag, true, 0);
        TaskLogger::log('微信读书封面高清升级 ' . $upgraded . ' 本');
    }

    private function syncCovers(array $localMap, $cache): int
    {
        $count = 0;
        foreach ($localMap as $book) {
            if (empty($book->coverUrl) || !$cache->get("coverUrl/{$book->coverUrl}")) {
                continue;
            }
            try {
                TaskLogger::log('补传封面 ' . $book->filename . '…');
                $file = Douban::download($book->coverUrl);
                if ($file && CoverManager::getInstance()->uploadCover($file, $book->filename)) {
                    $cache->delete("coverUrl/{$book->coverUrl}");
                    $count++;
                }
            } catch (Throwable $e) {
                Logger::warning('[SyncTask] 封面上传失败 ' . $book->filename . ': ' . $e->getMessage());
            }
        }
        return $count;
    }

    public function onStop(): void
    {
        Context::instance()->cache->set('sync-books', 'complete');
    }

    public function onAbort(Throwable $e): void
    {
        Logger::error('[SyncTask] 同步异常中止: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        TaskLogger::log('SyncTask 异常中止：' . $e->getMessage(), 'error');
        Context::instance()->cache->set('sync-books', 'complete');
    }
}
