<?php

declare(strict_types=1);

/**
 * Readest WebDAV wire 契约测试（无需 WebDAV / 数据库）。
 * 运行：php tests/ReadestCompatTest.php
 */

namespace {
    $srcRoot = dirname(__DIR__) . '/src';
    $GLOBALS['__readest_test_config'] = ['webdav.path' => '/'];

    if (!defined('DS')) {
        define('DS', DIRECTORY_SEPARATOR);
    }
    if (!defined('RUNTIME_PATH')) {
        define('RUNTIME_PATH', sys_get_temp_dir() . '/book-readest-test-' . getmypid());
    }

    spl_autoload_register(static function (string $class) use ($srcRoot): void {
        $path = $srcRoot . '/' . str_replace('\\', '/', $class) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    });
}

namespace nova\plugin\orm\object {
    if (!class_exists(Model::class, true)) {
        class Model
        {
            public int $id = 0;
        }
    }
}

namespace nova\framework\json {
    if (!class_exists(Json::class, true)) {
        final class Json
        {
            public static function encode(mixed $data): string
            {
                return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            public static function decode(string $raw, bool $assoc = false): mixed
            {
                $value = json_decode($raw, $assoc);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new \RuntimeException(json_last_error_msg());
                }
                return $value;
            }
        }
    }
}

namespace nova\framework {
    if (!function_exists('nova\framework\config')) {
        function config(string $key = '', mixed $value = null): mixed
        {
            if ($key === '') {
                return $GLOBALS['__readest_test_config'];
            }
            if (func_num_args() >= 2) {
                $GLOBALS['__readest_test_config'][$key] = $value;
                return null;
            }
            return $GLOBALS['__readest_test_config'][$key] ?? null;
        }
    }
}

namespace {
    use app\database\model\BookModel;
    use app\utils\ReadestFormat;
    use app\utils\ReadestLayout;
    use function nova\framework\config;

    $assertions = 0;
    $assertEq = static function (mixed $expected, mixed $actual, string $msg) use (&$assertions): void {
        $assertions++;
        if ($expected !== $actual) {
            fwrite(
                STDERR,
                "FAIL: {$msg}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n"
            );
            exit(1);
        }
    };
    $assertTrue = static function (bool $cond, string $msg) use (&$assertions): void {
        $assertions++;
        if (!$cond) {
            fwrite(STDERR, "FAIL: {$msg}\n");
            exit(1);
        }
    };

    // ---------------------------------------------------------------------
    // 1. 路径布局：webdav.path 即 Readest「远端路径」
    // ---------------------------------------------------------------------
    config('webdav.path', '/');
    $assertEq('/', ReadestLayout::root(), 'root default');
    $assertEq('/Readest', ReadestLayout::base(), 'base default');
    $assertEq('/Readest/books', ReadestLayout::booksDir(), 'books dir');
    $assertEq('/Readest/library.json', ReadestLayout::libraryJson(), 'library.json');
    $assertEq('/Readest/books/abc/config.json', ReadestLayout::configJson('abc'), 'config.json');
    $assertEq('/Readest/books/abc/cover.png', ReadestLayout::cover('abc'), 'cover.png');
    $assertEq(
        '/Readest/books/abc/My Book.epub',
        ReadestLayout::bookFile('abc', 'My Book', 'EPUB'),
        'book file'
    );

    config('webdav.path', '/dav/books');
    $assertEq('/dav/books/Readest', ReadestLayout::base(), 'custom remote path');

    config('webdav.path', '/Readest');
    $assertEq('/Readest', ReadestLayout::base(), 'path already points to Readest');

    config('webdav.path', '/Readest/books');
    $assertEq('/Readest', ReadestLayout::base(), 'path points to Readest/books');

    config('webdav.path', '/Apps/Books');
    $assertEq('/', ReadestLayout::root(), 'legacy Moon path is stripped');
    $assertEq('/Readest', ReadestLayout::base(), 'legacy Moon path maps to Readest base');

    config('webdav.path', '/');

    // ---------------------------------------------------------------------
    // 2. 文件名清洗与 partial MD5（与 Readest makeSafeFilename / partialMD5 对齐）
    // ---------------------------------------------------------------------
    $assertEq(
        'a_b_c_d_e_f_g_h_i',
        ReadestLayout::safeFileName('a<b:c"d/e\\f|g?h*i'),
        'safe filename replaces restricted characters'
    );
    $assertEq('con_', ReadestLayout::safeFileName('con'), 'reserved filename');
    $longName = str_repeat('书', 200);
    $assertEq(250, strlen(ReadestLayout::safeFileName($longName)), 'truncate to 250 bytes');
    $assertTrue(
        mb_check_encoding(ReadestLayout::safeFileName($longName), 'UTF-8'),
        'truncated filename stays valid UTF-8'
    );

    $tmpDir = RUNTIME_PATH . DS . 'readest' . DS;
    @mkdir($tmpDir, 0777, true);
    $sample = $tmpDir . 'sample.bin';
    $bytes = '';
    for ($i = 0; $i < 3000; $i++) {
        $bytes .= chr($i % 251);
    }
    file_put_contents($sample, $bytes);
    $assertEq(
        '1544ef7a46131a30cf328f55979db73d',
        ReadestLayout::partialMd5($sample),
        'partial md5 matches Readest JS offsets'
    );
    $empty = $tmpDir . 'empty.bin';
    file_put_contents($empty, '');
    $assertEq(
        'd41d8cd98f00b204e9800998ecf8427e',
        ReadestLayout::partialMd5($empty),
        'partial md5 of empty file'
    );

    // metaHash 只在 PDF/HTML 上带文件名盐，与 Readest isFilenameSalted 对齐。
    $hashBook = new BookModel();
    $hashBook->filename = 'Book.epub';
    $hashBook->bookName = 'Title';
    $hashBook->author = 'Author';
    $assertEq(md5('Title|Author|'), ReadestLayout::metaHashForBook($hashBook), 'epub metaHash has no filename salt');
    $hashBook->filename = 'Book.pdf';
    $assertEq(md5('Title|Author||Book'), ReadestLayout::metaHashForBook($hashBook), 'pdf metaHash is filename-salted');
    $hashBook->filename = 'Book.epub';
    $assertEq(
        md5('Title|Author|book-uuid'),
        ReadestLayout::metaHashForBook($hashBook, [
            'identifiers' => ['isbn:9781234567890', 'urn:uuid:book-uuid'],
        ]),
        'metaHash prefers uuid identifier like Readest'
    );

    // ---------------------------------------------------------------------
    // 3. library.json：schemaVersion=1，字段冻结，无设备本地字段
    // ---------------------------------------------------------------------
    $book = new BookModel();
    $book->filename = '科幻/三体.epub';
    $book->hash = str_repeat('a', 32);
    $book->metaHash = 'remote-meta-1234';
    $book->bookName = '三体';
    $book->author = '刘慈欣';
    $book->description = '科幻小说';
    $book->category = "科幻\n长篇";
    $book->addTime = 1000;
    $book->update_at = 2000;

    $entry = ReadestFormat::libraryEntry($book);
    $assertEq(str_repeat('a', 32), $entry['hash'], 'library hash');
    $assertEq('remote-meta-1234', $entry['metaHash'], 'library keeps remote metaHash');
    $assertEq($entry['metaHash'], ReadestFormat::bookFromEntry($entry)->metaHash, 'remote metaHash round-trips');
    $assertEq('EPUB', $entry['format'], 'library format');
    $assertEq('三体', $entry['title'], 'library title');
    $assertEq('三体.epub', $entry['originalFilename'], 'library originalFilename');
    $assertEq(['科幻', '长篇'], $entry['tags'], 'library tags');
    $assertEq(2000, $entry['updatedAt'], 'library updatedAt');
    foreach (['filePath', 'altFilePaths', 'coverImageUrl', 'downloadedAt', 'coverDownloadedAt'] as $field) {
        $assertTrue(!array_key_exists($field, $entry), "library omits {$field}");
    }

    $libraryRaw = ReadestFormat::buildLibrary([$book], 3000, [str_repeat('a', 32)]);
    $index = ReadestFormat::parseLibrary($libraryRaw);
    $assertTrue(is_array($index), 'library parses');
    $assertEq(1, $index['schemaVersion'], 'library schemaVersion');
    $assertEq(3000, $index['updatedAt'], 'library index updatedAt');
    $assertEq([str_repeat('a', 32)], $index['uploadedHashes'], 'library uploadedHashes');
    $assertEq(1, count($index['books']), 'library book count');
    $assertEq(null, ReadestFormat::parseLibrary('not json'), 'malformed library rejected');
    $assertEq(null, ReadestFormat::parseLibrary('{"schemaVersion":2,"books":[]}'), 'future schema rejected');

    // ---------------------------------------------------------------------
    // 4. config.json：进度与 booknotes
    // ---------------------------------------------------------------------
    $progress = new \app\database\model\ReadingProgressModel();
    $progress->filename = '科幻/三体.epub';
    $progress->percent = 37.0;
    $progress->timestamp = 1700000000123;
    $progress->locator = 'epubcfi(/6/8!/4/2)';

    $existingConfig = [
        'schemaVersion' => 1,
        'bookHash' => str_repeat('a', 32),
        'metaHash' => 'stale-meta',
        'config' => [
            'progress' => [10, 100],
            'xpointer' => '/p[9]',
            'updatedAt' => 1000,
        ],
        'booknotes' => [['id' => 'n1', 'text' => '保留']],
        'referencePageCount' => 320,
        'ttsPacks' => ['en' => ['voice-1']],
        'updatedAt' => 9999999999999,
    ];
    $configRaw = ReadestFormat::buildConfig(
        $progress,
        str_repeat('a', 32),
        'php-device-1',
        ReadestFormat::bookMetaHash($book),
        $existingConfig
    );
    $config = ReadestFormat::parseConfig($configRaw);
    $assertTrue(is_array($config), 'config parses');
    $assertEq(1, $config['schemaVersion'], 'config schemaVersion');
    $assertEq(str_repeat('a', 32), $config['bookHash'], 'config bookHash');
    $assertEq([37, 100], $config['config']['progress'], 'config progress');
    $assertEq('epubcfi(/6/8!/4/2)', $config['config']['location'], 'config location');
    $assertTrue(!array_key_exists('xpointer', $config['config']), 'config omits xpointer for CFI');
    $assertEq('readest-webdav-1', $config['writerVersion'], 'config writerVersion');
    $assertEq('php-device-1', $config['writerDeviceId'], 'config writerDeviceId');
    $assertEq(ReadestFormat::bookMetaHash($book), $config['metaHash'], 'config metaHash');
    $assertEq([['id' => 'n1', 'text' => '保留']], $config['booknotes'], 'config keeps booknotes');
    $assertEq(320, $config['referencePageCount'], 'config keeps referencePageCount');
    $assertEq(['en' => ['voice-1']], $config['ttsPacks'], 'config keeps ttsPacks');
    $assertTrue(!array_key_exists('viewSettings', $config['config']), 'remote config is trimmed');
    $assertEq(null, ReadestFormat::parseConfig('{"schemaVersion":1}'), 'config without config object rejected');

    // 百分比回写要保留 Readest 的真实总页数，不能压成 /100。
    $withTotal = $existingConfig;
    $withTotal['config']['progress'] = [10, 320];
    $withTotalRaw = ReadestFormat::buildConfig(
        $progress,
        str_repeat('a', 32),
        'php-device-1',
        '',
        $withTotal
    );
    $withTotalParsed = ReadestFormat::parseConfig($withTotalRaw);
    $assertTrue(is_array($withTotalParsed), 'config with real total parses');
    $assertEq([118, 320], $withTotalParsed['config']['progress'], 'config preserves page total');

    $pulled = ReadestFormat::progressFromConfig($config, $progress->filename);
    $assertTrue($pulled !== null, 'progress extracted');
    $assertEq(37.0, $pulled->percent, 'progress percent');
    $assertEq(1700000000123, $pulled->timestamp, 'progress timestamp uses config clock');
    $assertEq('epubcfi(/6/8!/4/2)', $pulled->locator, 'progress locator');

    // 信封 updatedAt 更晚也不能盖过 config.updatedAt（Readest 的合并规则）。
    $skewed = $config;
    $skewed['updatedAt'] = 9999999999999;
    $skewedPulled = ReadestFormat::progressFromConfig($skewed, $progress->filename);
    $assertTrue($skewedPulled !== null, 'skewed config extracts');
    $assertEq(1700000000123, $skewedPulled->timestamp, 'envelope clock never wins');

    // 显式的 0% 进度也是有效状态，不能当成「没有进度」丢弃。
    $zero = $config;
    $zero['config']['progress'] = [0, 100];
    unset($zero['config']['location'], $zero['config']['xpointer']);
    $zeroPulled = ReadestFormat::progressFromConfig($zero, $progress->filename);
    $assertTrue($zeroPulled !== null, 'zero progress is valid');
    $assertEq(0.0, $zeroPulled->percent, 'zero progress percent');

    // 不带定位的进度回写不能抹掉 Readest 已有的 XPointer。
    $locatorless = clone $progress;
    $locatorless->locator = '';
    $keptRaw = ReadestFormat::buildConfig(
        $locatorless,
        str_repeat('a', 32),
        'php-device-1',
        '',
        $existingConfig
    );
    $kept = ReadestFormat::parseConfig($keptRaw);
    $assertTrue(is_array($kept), 'kept config parses');
    $assertEq('/p[9]', $kept['config']['xpointer'], 'config keeps xpointer when locator omitted');

    $notesConfig = [
        'schemaVersion' => 1,
        'booknotes' => [
            [
                'id' => 'n1',
                'type' => 'annotation',
                'text' => '给岁月以文明',
                'note' => '批注',
                'style' => 'underline',
                'color' => 'yellow',
                'cfi' => 'epubcfi(/6/2)',
                'page' => 12,
                'xpointer0' => '/p[1]',
                'xpointer1' => '/p[2]',
                'createdAt' => 1700000000000,
                'updatedAt' => 1700000001000,
            ],
            [
                'id' => 'n2',
                'text' => '已删除',
                'deletedAt' => 1700000002000,
            ],
        ],
    ];
    $notes = ReadestFormat::annotationsFromConfig($notesConfig, '科幻/三体.epub');
    $assertEq(1, count($notes), 'deleted booknotes skipped');
    $assertEq('readest', $notes[0]->device_id, 'booknote device');
    $assertEq('highlight', $notes[0]->annotation_type, 'annotation type mapped');
    $assertEq('给岁月以文明', $notes[0]->text, 'booknote text');
    $assertEq('underline', $notes[0]->drawer, 'booknote style mapped');
    $assertEq('yellow', $notes[0]->color, 'booknote color mapped');
    $assertEq(12, $notes[0]->pageno, 'booknote page mapped');
    $assertEq('/p[1]', $notes[0]->pos0, 'booknote pos0');
    $assertEq('2023-11-14 22:13:21', $notes[0]->datetime_updated, 'booknote updatedAt');

    @unlink($sample);
    @unlink($empty);
    @rmdir($tmpDir);
    @rmdir(RUNTIME_PATH);

    echo "OK: {$assertions} assertions passed.\n";
}
