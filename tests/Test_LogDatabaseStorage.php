<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Admin\ReportPage;
use Buckaroo\Woocommerce\Hooks\CronEvents;
use Buckaroo\Woocommerce\Install\Migration\Versions\SetupTransactionsAndLogs;
use Buckaroo\Woocommerce\Services\LoggerStorage;

/**
 * Log entries kept in the database: Reports page and cleanup.
 */
class Test_LogDatabaseStorage extends WP_UnitTestCase
{
    private const MASTER_OPTION = 'woocommerce_buckaroo_mastersettings_settings';

    private $originalMaster;

    private $originalGet;

    private $originalRequest;

    private $originalRequestUri;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        global $wpdb;

        parent::setUp();
        $this->originalMaster = get_option(self::MASTER_OPTION, null);
        $this->originalGet = $_GET;
        $this->originalRequest = $_REQUEST;
        $this->originalRequestUri = $_SERVER['REQUEST_URI'] ?? null;
        $_GET = [];
        $_REQUEST = [];

        update_option(self::MASTER_OPTION, [
            'debugmode' => 'on',
            'logstorage' => LoggerStorage::STORAGE_DB,
        ]);

        $this->table = $wpdb->prefix . LoggerStorage::STORAGE_DB_TABLE;

        // Same schema as an installed shop.
        $createLogTable = new ReflectionMethod(SetupTransactionsAndLogs::class, 'create_log_table');
        $createLogTable->setAccessible(true);
        $createLogTable->invoke(new SetupTransactionsAndLogs());

        $wpdb->query("DELETE FROM {$this->table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    protected function tearDown(): void
    {
        $_GET = $this->originalGet;
        $_REQUEST = $this->originalRequest;
        if ($this->originalRequestUri === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->originalRequestUri;
        }

        if ($this->originalMaster === null) {
            delete_option(self::MASTER_OPTION);
        } else {
            update_option(self::MASTER_OPTION, $this->originalMaster);
        }

        parent::tearDown();
    }

    // Report page

    public function test_overview_is_empty_without_entries(): void
    {
        $this->assertStringContainsString('No logs yet', $this->overview());
    }

    public function test_overview_counts_the_stored_entries_per_day(): void
    {
        $this->insertEntries(3);

        $html = $this->overview();

        $this->assertStringContainsString('3 entries', $html);
        $this->assertStringContainsString('log_file=01-06-2026.log', html_entity_decode($html));
    }

    public function test_entries_are_listed_newest_first_in_pages_of_fifty(): void
    {
        $this->insertEntries(120);

        $this->assertSame($this->expectedMessages(120, 1, 50), $this->messagesOnPage(1));
        $this->assertSame($this->expectedMessages(120, 51, 100), $this->messagesOnPage(2));
        $this->assertSame($this->expectedMessages(120, 101, 120), $this->messagesOnPage(3));
    }

    public function test_listed_entries_carry_the_stored_time_and_an_escaped_message(): void
    {
        $this->insertEntry('2026-01-02 03:04:05', '<b>message</b>');

        $html = $this->viewer('02-01-2026', 1);

        $this->assertStringContainsString('03:04:05', $html);
        $this->assertStringContainsString('&lt;b&gt;message&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>message</b>', $html);
    }

    public function test_a_day_without_entries_is_reported_as_missing(): void
    {
        $this->assertStringContainsString('No log found for this day', $this->viewer('01-06-2026', 1));
    }

    // Cleanup

    public function test_cleanup_removes_only_entries_older_than_the_retention_period(): void
    {
        $staleDate = (new DateTime())->sub(new DateInterval('P' . CronEvents::LOG_STALE_DAYS . 'D'));

        $this->insertEntry((new DateTime())->format('Y-m-d H:i:s'), 'now');
        $this->insertEntry((clone $staleDate)->modify('+1 minute')->format('Y-m-d H:i:s'), 'just-inside');
        $this->insertEntry((clone $staleDate)->modify('-1 minute')->format('Y-m-d H:i:s'), 'just-outside');
        $this->insertEntry((new DateTime())->modify('-60 days')->format('Y-m-d H:i:s'), 'long-expired');

        (new CronEvents())->clean_logger_storage();

        $this->assertSame(['just-inside', 'now'], $this->storedMessages());
    }

    public function test_cleanup_of_an_empty_table_does_nothing(): void
    {
        global $wpdb;

        (new CronEvents())->clean_logger_storage();

        $this->assertSame('', $wpdb->last_error);
        $this->assertSame([], $this->storedMessages());
    }

    public function test_cleanup_with_file_storage_leaves_database_entries_alone(): void
    {
        update_option(self::MASTER_OPTION, [
            'debugmode' => 'on',
            'logstorage' => LoggerStorage::STORAGE_FILE,
        ]);
        add_filter('buckaroo_log_directory', [$this, 'missingDirectory']);

        $this->insertEntry((new DateTime())->modify('-60 days')->format('Y-m-d H:i:s'), 'long-expired');

        try {
            (new CronEvents())->clean_logger_storage();
        } finally {
            remove_filter('buckaroo_log_directory', [$this, 'missingDirectory']);
        }

        $this->assertSame(['long-expired'], $this->storedMessages());
    }

    public function missingDirectory(): string
    {
        return trailingslashit(get_temp_dir()) . 'buckaroo-log-test-missing-' . wp_generate_password(8, false);
    }

    /** Entry n is n minutes older than entry 1, so entry 1 is the newest. */
    private function insertEntries(int $count): void
    {
        $base = new DateTime('2026-06-01 12:00:00');

        for ($n = 1; $n <= $count; $n++) {
            $this->insertEntry((clone $base)->modify('-' . $n . ' minutes')->format('Y-m-d H:i:s'), 'entry-' . $n);
        }
    }

    private function insertEntry(string $date, string $message): void
    {
        global $wpdb;

        $wpdb->insert($this->table, [
            'date' => $date,
            'process_id' => 'test',
            'message' => $message,
            'location_id' => 'test',
        ]);
    }

    private function expectedMessages(int $count, int $from, int $to): array
    {
        $messages = [];

        for ($n = $from; $n <= min($to, $count); $n++) {
            $messages[] = 'entry-' . $n;
        }

        return $messages;
    }

    private function overview(): string
    {
        ob_start();
        (new ReportPage())->output_report();

        return (string) ob_get_clean();
    }

    private function viewer(string $date, int $page): string
    {
        $_GET['paged'] = (string) $page;
        // paginate_links() reads the current URL
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php';
        ob_start();
        (new ReportPage())->display_log_file($date . '.log');

        return (string) ob_get_clean();
    }

    /** Messages shown on a page of the 01-06-2026 viewer, in order */
    private function messagesOnPage(int $page): array
    {
        preg_match_all('#<span class="bk-log-entry__summary">([^<]*)</span>#', $this->viewer('01-06-2026', $page), $matches);

        return array_map('html_entity_decode', $matches[1]);
    }

    private function storedMessages(): array
    {
        global $wpdb;

        return $wpdb->get_col("SELECT `message` FROM {$this->table} ORDER BY `message` ASC"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }
}
