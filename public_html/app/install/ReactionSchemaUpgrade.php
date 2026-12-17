<?php

declare(strict_types=1);

namespace Causette\Installation;

use Causette\Chat\ReactionCatalog;
use Database;
use PDO;
use RuntimeException;
use Setting;
use Throwable;

require_once __DIR__ . '/../core/ReactionCatalog.php';
require_once __DIR__ . '/InstallDatabase.php';

final class ReactionSchemaUpgrade
{
    public const TARGET = '1.0.4';
    public const API_LIMIT_TARGET = '1.0.5';
    public const GROUP_NOTIFICATIONS_TARGET = '1.0.6';
    public const OPENMOJI_TARGET = '1.0.7';
    public const THREADS_TARGET = '1.0.8';
    public const DRAFTS_TARGET = '1.0.9';
    public const DOCUMENTS_TARGET = '1.0.10';
    public const DOCUMENT_FOLDERS_TARGET = '1.0.11';
    public const CONVERSATION_ACTIONS_TARGET = '1.0.12';
    public const DOCUMENT_FOLDER_COLORS_TARGET = '1.0.13';
    public const THREAD_READ_STATES_TARGET = '1.0.14';
    public const FRIENDSHIP_SCOPE_TARGET = '1.0.15';
    public const THREAD_PARITY_TARGET = '1.0.16';
    public const LINK_PREVIEWS_TARGET = '1.0.17';
    public const TARGETS = [self::TARGET, self::API_LIMIT_TARGET, self::GROUP_NOTIFICATIONS_TARGET, self::OPENMOJI_TARGET,
        self::THREADS_TARGET, self::DRAFTS_TARGET, self::DOCUMENTS_TARGET, self::DOCUMENT_FOLDERS_TARGET,
        self::CONVERSATION_ACTIONS_TARGET, self::DOCUMENT_FOLDER_COLORS_TARGET, self::THREAD_READ_STATES_TARGET,
        self::FRIENDSHIP_SCOPE_TARGET, self::THREAD_PARITY_TARGET, self::LINK_PREVIEWS_TARGET];
    public const PROGRESS_KEY = 'reaction_schema_upgrade_104';
    private const ORIGINAL_NOTIFICATION_TYPES = "'message','call','friend_request','friend_request_accepted','report','poke'";
    private const GROUP_NOTIFICATION_TYPES = "'group_join_request','group_join_approved','group_join_denied'";
    private const TABLES = [
        'message_reactions' => 'chk_message_reactions_code',
        'post_reactions' => 'chk_post_reactions_code',
    ];

    public static function apply(string $expectedVersion, string $targetVersion = self::TARGET): bool
    {
        $connection = Database::getInstance();
        $database = (string)$connection->query('SELECT DATABASE()')->fetchColumn();
        $lock = 'causette:schema:' . substr(hash('sha256', strtolower($database)), 0, 40);
        if ($database === '' || (string)Database::query('SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== '1') {
            return false;
        }

        $previousTimeout = null;
        try {
            if (Setting::get('database_version') !== $expectedVersion) {
                return false;
            }
            $previousTimeout = (int)$connection->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $connection->exec('SET SESSION lock_wait_timeout = 5');
            $usesOpenMoji = version_compare($targetVersion, self::OPENMOJI_TARGET, '>=');
            if (version_compare($expectedVersion, self::TARGET, '<')) {
                $server = (string)$connection->query('SELECT VERSION()')->fetchColumn();
                $drop = stripos($server, 'MariaDB') === false ? 'DROP CHECK' : 'DROP CONSTRAINT';
                $step = 0;
                foreach (self::TABLES as $table => $oldCheck) {
                    self::applyTable($connection, $table, $oldCheck, $drop, $usesOpenMoji);
                    Setting::set(self::PROGRESS_KEY, (string)++$step);
                }
            }

            if (version_compare($targetVersion, self::API_LIMIT_TARGET, '>=')) {
                self::installApiLimits($connection);
            }
            if (version_compare($targetVersion, self::GROUP_NOTIFICATIONS_TARGET, '>=')) {
                self::installGroupNotificationTypes($connection);
            }
            if ($usesOpenMoji && version_compare($expectedVersion, self::OPENMOJI_TARGET, '<')) {
                self::installOpenMojiCodes($connection);
            }
            if (version_compare($targetVersion, self::THREADS_TARGET, '>=')
                && version_compare($expectedVersion, self::THREADS_TARGET, '<')) {
                self::installThreadReplies($connection);
            }
            if (version_compare($targetVersion, self::DRAFTS_TARGET, '>=')
                && version_compare($expectedVersion, self::DRAFTS_TARGET, '<')) {
                self::installComposerDrafts($connection);
            }

            if ($targetVersion === self::DOCUMENTS_TARGET) {
                self::installLegacyDocuments($connection);
            } elseif (version_compare($targetVersion, self::DOCUMENT_FOLDERS_TARGET, '>=')
                && version_compare($expectedVersion, self::DOCUMENT_FOLDERS_TARGET, '<')) {
                self::installDocumentFolders($connection);
            }
            if (version_compare($targetVersion, self::CONVERSATION_ACTIONS_TARGET, '>=')
                && version_compare($expectedVersion, self::CONVERSATION_ACTIONS_TARGET, '<')) {
                self::installConversationActions($connection);
            }
            if (version_compare($targetVersion, self::DOCUMENT_FOLDER_COLORS_TARGET, '>=')
                && version_compare($expectedVersion, self::DOCUMENT_FOLDER_COLORS_TARGET, '<')) {
                self::installDocumentFolderColors($connection);
            }
            if (version_compare($targetVersion, self::THREAD_READ_STATES_TARGET, '>=')
                && version_compare($expectedVersion, self::THREAD_READ_STATES_TARGET, '<')) {
                self::installThreadReadStates($connection);
            }
            if (version_compare($targetVersion, self::FRIENDSHIP_SCOPE_TARGET, '>=')
                && version_compare($expectedVersion, self::FRIENDSHIP_SCOPE_TARGET, '<')) {
                self::installFriendshipScope($connection);
            }
            if (version_compare($targetVersion, self::THREAD_PARITY_TARGET, '>=')
                && version_compare($expectedVersion, self::THREAD_PARITY_TARGET, '<')) {
                self::installThreadParity($connection);
                require_once __DIR__ . '/PollTimelineUpgrade.php';
                PollTimelineUpgrade::apply($connection);
            }
            if (version_compare($targetVersion, self::LINK_PREVIEWS_TARGET, '>=')
                && version_compare($expectedVersion, self::LINK_PREVIEWS_TARGET, '<')) {
                self::installLinkPreviews($connection);
            }

            return Setting::advanceDatabaseVersion($expectedVersion, $targetVersion);
        } finally {
            try {
                if ($previousTimeout !== null) {
                    $connection->exec('SET SESSION lock_wait_timeout = ' . $previousTimeout);
                }
            } finally {
                try {
                    Database::query('SELECT RELEASE_LOCK(?)', [$lock]);
                } catch (Throwable) {
                    // A closed connection releases its advisory lock.
                }
            }
        }
    }

    private static function installLinkPreviews(PDO $connection): void
    {
        foreach (['messages', 'thread_replies'] as $table) {
            $column = static fn() => Database::query(
                "SELECT DATA_TYPE, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'link_preview_data'",
                [$table],
            )->fetch();
            $existing = $column();
            if (!$existing) {
                $connection->exec("ALTER TABLE $table ADD COLUMN link_preview_data MEDIUMTEXT COLLATE utf8mb4_bin NULL");
                $existing = $column();
            }
            if (!$existing || $existing->DATA_TYPE !== 'mediumtext' || $existing->COLLATION_NAME !== 'utf8mb4_bin'
                || $existing->IS_NULLABLE !== 'YES') {
                throw new RuntimeException('The link preview schema is incomplete.');
            }
        }
    }

    private static function installThreadParity(PDO $connection): void
    {
        $columns = static fn(string $table): array => Database::query(
            "SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE,
                    CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END,
                    CASE WHEN COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT = 'NULL' THEN NULL ELSE COLUMN_DEFAULT END
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                ORDER BY ORDINAL_POSITION",
            [$table],
        )->fetchAll(PDO::FETCH_NUM);
        $quoteColumn = static fn(): array => array_values(array_filter($columns('thread_replies'),
            static fn(array $column): bool => $column[0] === 'quoted_reply_id'));
        if ($quoteColumn() === []) {
            $connection->exec('ALTER TABLE thread_replies ADD COLUMN quoted_reply_id INT NULL DEFAULT NULL');
        }
        if (self::documentIndex('thread_replies', 'idx_thread_reply_page', 1) === ['root_id', 'id']) {
            $connection->exec('ALTER TABLE thread_replies DROP INDEX idx_thread_reply_page,
                ADD UNIQUE KEY idx_thread_reply_page (root_id, id)');
        }
        if ($quoteColumn() !== [['quoted_reply_id', 'int', 'YES', '', null]]
            || self::documentIndex('thread_replies', 'idx_thread_reply_page', 0) !== ['root_id', 'id']) {
            throw new RuntimeException('The thread parity reply schema is incomplete.');
        }

        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['thread_reply_pins']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_reply_pins'")->fetchColumn();
        if ($engine !== 'InnoDB' || $columns('thread_reply_pins') !== [
            ['root_id', 'int', 'NO', '', null], ['reply_id', 'int', 'NO', '', null],
        ] || self::documentIndex('thread_reply_pins', 'PRIMARY', 0) !== ['root_id']
            || self::documentReference('thread_reply_pins', 'fk_thread_pin_reply') !== [
                ['root_id', 'thread_replies', 'root_id', 'CASCADE'], ['reply_id', 'thread_replies', 'id', 'CASCADE'],
            ]) {
            throw new RuntimeException('The thread parity pin schema is incomplete.');
        }
    }

    private static function installLegacyDocuments(PDO $connection): void
    {
        $connection->exec('CREATE TABLE IF NOT EXISTS documents (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            owner_id INT NULL,
            original_name VARCHAR(255) NOT NULL,
            file_extension VARCHAR(8) NOT NULL,
            file_size BIGINT UNSIGNED NOT NULL,
            allow_member_delete TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP NULL,
            deleted_at TIMESTAMP NULL,
            CONSTRAINT fk_documents_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
            KEY idx_documents_cleanup (deleted_at, expires_at)
        ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::verifyDocuments($connection);
    }

    private static function installConversationActions(PDO $connection): void
    {
        $columns = static function (string $table, array $names): array {
            $placeholders = implode(', ', array_fill(0, count($names), '?'));
            return Database::query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLLATION_NAME,
                    CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END,
                    CASE WHEN COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT = 'NULL' THEN NULL ELSE COLUMN_DEFAULT END,
                    CHARACTER_MAXIMUM_LENGTH
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                    AND COLUMN_NAME IN ($placeholders) ORDER BY COLUMN_NAME", [$table, ...$names])->fetchAll(PDO::FETCH_NUM);
        };
        $replyColumns = ['deleted_at', 'edited_at', 'original_content_digest'];
        if ($columns('thread_replies', $replyColumns) === []) {
            $connection->exec('ALTER TABLE thread_replies ADD COLUMN edited_at DATETIME NULL DEFAULT NULL,
                ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL,
                ADD COLUMN original_content_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL');
        }
        if ($columns('chat_members', ['manually_unread']) === []) {
            $connection->exec('ALTER TABLE chat_members ADD COLUMN manually_unread TINYINT(1) NOT NULL DEFAULT 0');
        }
        if ($columns('attachments', ['thread_reply_id']) === []) {
            $connection->exec('ALTER TABLE attachments ADD COLUMN thread_reply_id INT NULL DEFAULT NULL,
                ADD CONSTRAINT fk_attachment_thread_reply FOREIGN KEY (thread_reply_id) REFERENCES thread_replies(id) ON DELETE CASCADE');
        }
        if ($columns('documents', ['display_name']) === []) {
            $connection->exec('ALTER TABLE documents ADD COLUMN display_name VARCHAR(255) NULL DEFAULT NULL');
        }
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['thread_reply_reactions']);
        if ($columns('thread_replies', $replyColumns) != [
            ['deleted_at', 'datetime', 'YES', null, '', null, null],
            ['edited_at', 'datetime', 'YES', null, '', null, null],
            ['original_content_digest', 'char', 'YES', 'ascii_bin', '', null, 64],
        ] || $columns('chat_members', ['manually_unread']) != [['manually_unread', 'tinyint', 'NO', null, '', '0', null]]
            || $columns('attachments', ['thread_reply_id']) !== [['thread_reply_id', 'int', 'YES', null, '', null, null]]
            || $columns('documents', ['display_name']) != [['display_name', 'varchar', 'YES', 'utf8mb4_unicode_ci', '', null, 255]]
            || self::documentReference('attachments', 'fk_attachment_thread_reply') !== [['thread_reply_id', 'thread_replies', 'id', 'CASCADE']]
            || $columns('thread_reply_reactions', ['reply_id', 'user_id', 'reaction_code']) != [
                ['reaction_code', 'varchar', 'NO', 'ascii_bin', '', null, 128],
                ['reply_id', 'int', 'NO', null, '', null, null], ['user_id', 'int', 'NO', null, '', null, null],
            ]
            || self::documentIndex('thread_reply_reactions', 'PRIMARY', 0) !== ['reply_id', 'user_id']
            || self::documentReference('thread_reply_reactions', 'fk_thread_reaction_reply') !== [['reply_id', 'thread_replies', 'id', 'CASCADE']]
            || self::documentReference('thread_reply_reactions', 'fk_thread_reaction_account') !== [['user_id', 'users', 'id', 'CASCADE']]
        ) {
            throw new RuntimeException('The conversation actions migration is incomplete.');
        }
    }

    private static function installDocumentFolderColors(PDO $connection): void
    {
        $readColumn = static fn() => $connection->query("SELECT COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'document_folders' AND COLUMN_NAME = 'color'")->fetch(PDO::FETCH_NUM);
        $column = $readColumn();
        if ($column === false) {
            $connection->exec("ALTER TABLE document_folders
                ADD COLUMN color VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'default'");
            $column = $readColumn();
        }
        // MariaDB includes SQL quotes in string defaults and MySQL returns the unquoted value.
        if (!in_array($column, [
            ['varchar(16)', 'ascii_bin', 'NO', 'default'], ['varchar(16)', 'ascii_bin', 'NO', "'default'"],
        ], true)) {
            throw new RuntimeException('The folder colors migration is incomplete.');
        }
    }

    private static function installThreadReadStates(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['thread_read_states']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_read_states'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_read_states'
            ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        if ($engine !== 'InnoDB' || $columns !== [
            ['root_id', 'int', 'NO', ''], ['user_id', 'int', 'NO', ''], ['last_read_reply_id', 'int', 'NO', ''],
        ] || self::documentIndex('thread_read_states', 'PRIMARY', 0) !== ['root_id', 'user_id']
            || self::documentReference('thread_read_states', 'fk_thread_read_states_root') !== [['root_id', 'messages', 'id', 'CASCADE']]
            || self::documentReference('thread_read_states', 'fk_thread_read_states_account') !== [['user_id', 'users', 'id', 'CASCADE']]
        ) {
            throw new RuntimeException('The thread read state migration is incomplete.');
        }
    }

    private static function installFriendshipScope(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['friendship_modes']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friendship_modes'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, IS_NULLABLE,
                CASE WHEN DATA_TYPE = 'int' AND COLUMN_TYPE NOT LIKE '%unsigned%' THEN 'int' ELSE COLUMN_TYPE END
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friendship_modes'
            ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        if ($engine !== 'InnoDB' || $columns !== [['user_id', 'NO', 'int'], ['mode', 'NO', "enum('current','future')"]]
            || self::documentIndex('friendship_modes', 'PRIMARY', 0) !== ['user_id']
            || self::documentIndex('friendship_modes', 'idx_friendship_modes_mode', 1) !== ['mode', 'user_id']
            || self::documentReference('friendship_modes', 'fk_friendship_modes_user') !== [['user_id', 'users', 'id', 'CASCADE']]
        ) {
            throw new RuntimeException('The friendship modes table is incomplete.');
        }

        $readFlags = static fn(): array => $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friends'
                AND COLUMN_NAME IN ('auto_by_friend', 'auto_by_user', 'auto_excluded') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
        $expectedFlags = [
            ['auto_by_friend', 'tinyint(1)', 'NO', '0'],
            ['auto_by_user', 'tinyint(1)', 'NO', '0'],
            ['auto_excluded', 'tinyint(1)', 'NO', '0'],
        ];
        $flags = $readFlags();
        $additions = array_diff_key([
            'auto_by_user' => 'ADD COLUMN auto_by_user TINYINT(1) NOT NULL DEFAULT 0 AFTER created_at',
            'auto_by_friend' => 'ADD COLUMN auto_by_friend TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_by_user',
            'auto_excluded' => 'ADD COLUMN auto_excluded TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_by_friend',
        ], array_column($flags, null, 0));
        if ($additions !== []) {
            $connection->exec('ALTER TABLE friends ' . implode(', ', $additions));
            $flags = $readFlags();
        }
        if ($flags !== $expectedFlags) {
            throw new RuntimeException('The friendship flags migration is incomplete.');
        }
    }

    private static function installDocumentFolders(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['document_folders']);
        $folderShape = $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_folders' AND COLUMN_NAME <> 'color'
            ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        $folderShape = array_map(static function (array $column): array {
            $column[7] = $column[7] === null ? null : (int)$column[7];
            return $column;
        }, $folderShape);
        $folderEngine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_folders'")->fetchColumn();
        if ($folderEngine !== 'InnoDB' || $folderShape !== [
            ['id', 'int', 'NO', 'PRI', 'auto_increment', 'unsigned', null, null],
            ['owner_id', 'int', 'YES', 'MUL', '', '', null, null],
            ['name', 'varchar', 'NO', 'UNI', '', '', 'utf8mb4_unicode_ci', 100],
        ] || self::documentIndex('document_folders', 'PRIMARY', 0) !== ['id']
            || self::documentIndex('document_folders', 'uniq_document_folders_name', 0) !== ['name']
            || self::documentReference('document_folders', 'fk_document_folders_owner') !== [['owner_id', 'users', 'id', 'SET NULL']]
        ) {
            throw new RuntimeException('The document folders table is incomplete.');
        }

        $connection->exec($tables['documents']);
        self::verifyDocuments($connection);
        $columns = static fn(): array => $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END,
                CASE WHEN COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT = 'NULL' THEN NULL ELSE COLUMN_DEFAULT END
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'
                AND COLUMN_NAME IN ('folder_id', 'content_verified') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
        if ($columns() === []) {
            $connection->exec('ALTER TABLE documents
                ADD COLUMN folder_id INT UNSIGNED NULL DEFAULT NULL,
                ADD COLUMN content_verified TINYINT(1) NOT NULL DEFAULT 1,
                ADD KEY idx_documents_folder (folder_id, created_at, id),
                ADD CONSTRAINT fk_documents_folder FOREIGN KEY (folder_id) REFERENCES document_folders(id) ON DELETE SET NULL');
        }
        if ($columns() !== [['content_verified', 'tinyint', 'NO', '', '1'], ['folder_id', 'int', 'YES', 'unsigned', null]]
            || self::documentIndex('documents', 'idx_documents_folder', 1) !== ['folder_id', 'created_at', 'id']
            || self::documentReference('documents', 'fk_documents_folder') !== [['folder_id', 'document_folders', 'id', 'SET NULL']]
        ) {
            throw new RuntimeException('The document folders migration is incomplete.');
        }
    }

    private static function documentIndex(string $table, string $index, int $nonUnique): array
    {
        return Database::query('SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = ? AND SUB_PART IS NULL
            ORDER BY SEQ_IN_INDEX', [$table, $index, $nonUnique])->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function documentReference(string $table, string $constraint): array
    {
        return Database::query('SELECT kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = ? AND rc.CONSTRAINT_NAME = ?
                AND kcu.REFERENCED_TABLE_SCHEMA = DATABASE() ORDER BY kcu.ORDINAL_POSITION', [$table, $constraint])->fetchAll(PDO::FETCH_NUM);
    }

    private static function verifyDocuments(PDO $connection): void
    {
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'
                AND COLUMN_NAME NOT IN ('folder_id', 'content_verified', 'display_name') ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        $reference = $connection->query("SELECT kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = 'documents'
              AND kcu.COLUMN_NAME = 'owner_id' AND kcu.REFERENCED_TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_NUM);
        $types = array_map(static fn(array $column): array => [
            $column[0], preg_replace('/^(int|bigint|tinyint)\(\d+\)/', '$1', $column[1]), $column[2], $column[3],
        ], $columns);
        if ($engine !== 'InnoDB' || $reference !== [['users', 'id', 'SET NULL']] || $types !== [
            ['id', 'char(32)', 'NO', 'PRI'], ['owner_id', 'int', 'YES', 'MUL'], ['original_name', 'varchar(255)', 'NO', ''],
            ['file_extension', 'varchar(8)', 'NO', ''], ['file_size', 'bigint unsigned', 'NO', ''],
            ['allow_member_delete', 'tinyint', 'NO', ''], ['created_at', 'timestamp', 'NO', ''],
            ['expires_at', 'timestamp', 'YES', ''], ['deleted_at', 'timestamp', 'YES', 'MUL'],
        ]) {
            throw new RuntimeException('The documents table is incomplete.');
        }
    }

    private static function installComposerDrafts(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['chat_drafts']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, CHARACTER_SET_NAME,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts' ORDER BY ORDINAL_POSITION")
            ->fetchAll(PDO::FETCH_NUM);
        $key = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_COLUMN);
        $reference = $connection->query("SELECT CASE WHEN kcu.REFERENCED_TABLE_SCHEMA = DATABASE() THEN rc.REFERENCED_TABLE_NAME END,
                kcu.COLUMN_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = 'chat_drafts'")->fetchAll(PDO::FETCH_NUM);
        if ($engine !== 'InnoDB' || $key !== ['member_id'] || $columns !== [
            ['member_id', 'int', 'NO', null, ''], ['text', 'mediumtext', 'NO', 'utf8mb4', ''],
            ['revision', 'int', 'NO', null, 'unsigned'],
        ] || $reference !== [['chat_members', 'member_id', 'id', 'CASCADE']]) {
            throw new RuntimeException('The composer drafts table is incomplete.');
        }
    }

    private static function installThreadReplies(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['thread_replies']);
        $connection->exec($tables['thread_followers']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_replies'")->fetchColumn();
        $references = static fn(string $table): array => Database::query("SELECT rc.REFERENCED_TABLE_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = ? ORDER BY rc.REFERENCED_TABLE_NAME", [$table])
            ->fetchAll(PDO::FETCH_NUM);
        $cascades = [['messages', 'root_id', 'id', 'CASCADE'], ['users', 'user_id', 'id', 'CASCADE']];
        // The shared fresh schema can create the preview column before its own migration validates it.
        $columns = $connection->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_replies' AND COLUMN_NAME <> 'link_preview_data'
            ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $legacyColumns = ['id', 'root_id', 'user_id', 'client_key', 'content', 'created_at'];
        $currentColumns = [...$legacyColumns, 'edited_at', 'deleted_at', 'original_content_digest'];
        $pageIndex = ['root_id', 'id'];
        if ($engine !== 'InnoDB' || !in_array($columns, [$legacyColumns, $currentColumns, [...$currentColumns, 'quoted_reply_id']], true)
            || (self::documentIndex('thread_replies', 'idx_thread_reply_page', 1) !== $pageIndex
                && self::documentIndex('thread_replies', 'idx_thread_reply_page', 0) !== $pageIndex)
            || self::documentIndex('thread_replies', 'uniq_thread_reply_request', 0) !== ['root_id', 'user_id', 'client_key']
            || $references('thread_replies') !== $cascades) {
            throw new RuntimeException('The thread replies table is incomplete.');
        }
        $followerKey = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_followers' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($followerKey !== ['root_id', 'user_id'] || $references('thread_followers') !== $cascades) {
            throw new RuntimeException('The thread followers table is incomplete.');
        }
    }

    private static function installOpenMojiCodes(PDO $connection): void
    {
        $drop = stripos((string)$connection->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') === false
            ? 'DROP CHECK' : 'DROP CONSTRAINT';
        $step = 0;
        foreach (self::TABLES as $table => $prefix) {
            $legacy = $prefix . '_v3';
            $current = $prefix . '_v4';
            $constraints = static fn() => Database::query(
                "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'
                   AND CONSTRAINT_NAME IN (?, ?)",
                [$table, $legacy, $current]
            )->fetchAll(PDO::FETCH_COLUMN);
            if ($constraints() === [$legacy]) {
                $connection->exec("ALTER TABLE `$table` $drop `$legacy`,
                    MODIFY reaction_code VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    ADD CONSTRAINT `$current` CHECK (CHAR_LENGTH(reaction_code) BETWEEN 2 AND 128)");
            }
            $column = Database::query(
                "SELECT CHARACTER_MAXIMUM_LENGTH, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'reaction_code'",
                [$table]
            )->fetch(PDO::FETCH_ASSOC);
            $clause = Database::query(
                'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?', [$current]
            )->fetchColumn();
            $normalized = preg_replace('/[\x60()\s]/', '', strtolower((string)$clause));
            if ($constraints() !== [$current] || (int)($column['CHARACTER_MAXIMUM_LENGTH'] ?? 0) !== 128
                || ($column['COLLATION_NAME'] ?? '') !== 'ascii_bin' || ($column['IS_NULLABLE'] ?? '') !== 'NO'
                || $normalized !== 'char_lengthreaction_codebetween2and128') {
                throw new RuntimeException('The OpenMoji reaction schema is incomplete.');
            }
            if ($drop === 'DROP CHECK' && Database::query(
                'SELECT ENFORCED FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                [$table, $current]
            )->fetchColumn() !== 'YES') {
                throw new RuntimeException('The OpenMoji reaction constraint is not enforced.');
            }
            Setting::set(self::PROGRESS_KEY, (string)++$step);
        }
    }

    private static function installApiLimits(PDO $connection): void
    {
        $table = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_rate_limits'")->fetchColumn();
        if ($table === false) {
            [$tables] = InstallDatabase::schema();
            $connection->exec($tables['api_rate_limits']);
        } elseif ($table !== 'InnoDB') {
            throw new RuntimeException('The API rate-limit table must use InnoDB.');
        }

        $columns = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_rate_limits'
                AND INDEX_NAME = 'uniq_api_rate_limit' AND NON_UNIQUE = 0
            ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        if ($columns !== ['bucket_start', 'ip_address', 'user_id', 'route_key', 'method']) {
            throw new RuntimeException('The API rate-limit table needs the expected unique index.');
        }
    }

    private static function installGroupNotificationTypes(PDO $connection): void
    {
        $columnType = "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'type' AND IS_NULLABLE = 'NO'";
        $original = 'enum(' . self::ORIGINAL_NOTIFICATION_TYPES . ')';
        $expected = 'enum(' . self::ORIGINAL_NOTIFICATION_TYPES . ',' . self::GROUP_NOTIFICATION_TYPES . ')';
        $current = $connection->query($columnType)->fetchColumn();
        if ($current === $original) {
            // Append enum values to preserve existing classifications and allow a retry after committed DDL.
            $connection->exec('ALTER TABLE notifications MODIFY COLUMN type ' . $expected . ' NOT NULL');
            $current = $connection->query($columnType)->fetchColumn();
        }
        if ($current !== $expected) {
            throw new RuntimeException('Unexpected notification type column.');
        }
    }

    private static function applyTable(PDO $connection, string $table, string $baseCheck, string $drop, bool $upgradingOpenMoji): void
    {
        $previousCheck = $baseCheck . '_v2';
        $newCheck = $baseCheck . '_v3';
        $openMojiCheck = $baseCheck . '_v4';
        $checks = Database::query(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'
                 AND CONSTRAINT_NAME IN (?, ?, ?, ?)",
            [$table, $baseCheck, $previousCheck, $newCheck, $openMojiCheck],
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($upgradingOpenMoji && $checks === [$openMojiCheck]) {
            // The final step verifies this table again before advancing the schema marker.
            return;
        }

        // A DDL statement can have committed before its journal write. Verify that state on retry.
        if ($checks === [$baseCheck] || $checks === [$previousCheck]) {
            $oldCheck = $checks[0];
            $codes = implode(',', array_map($connection->quote(...), ReactionCatalog::CODES));
            $connection->exec("ALTER TABLE `$table` $drop `$oldCheck`,
                ADD CONSTRAINT `$newCheck` CHECK (reaction_code IN ($codes))");
        } elseif ($checks !== [$newCheck]) {
            throw new RuntimeException('Unexpected reaction table constraints.');
        }

        $clause = Database::query(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
            [$newCheck],
        )->fetchColumn();
        // MySQL may escape the generated string delimiters in information_schema.
        $normalized = is_string($clause)
            ? preg_replace("/_[a-z0-9]+(?=')|[\s()`]/i", '', str_replace("\\'", "'", $clause))
            : '';
        $expected = "reaction_codein'" . implode("','", ReactionCatalog::CODES) . "'";
        if (strcasecmp($normalized, $expected) !== 0) {
            throw new RuntimeException('The updated reaction constraint does not match the catalog.');
        }
        if ($drop === 'DROP CHECK' && Database::query(
            'SELECT ENFORCED FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $newCheck],
        )->fetchColumn() !== 'YES') {
            throw new RuntimeException('The updated reaction constraint is not enforced.');
        }
    }
}
