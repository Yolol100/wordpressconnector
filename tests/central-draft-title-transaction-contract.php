<?php
/** Synthetic contract for the exact draft-title transaction. No WordPress site or database. */
declare(strict_types=1);

require_once dirname(__DIR__) . '/plugin/wordpressconnector/includes/Adapters/trait-centraldrafttitletransactionmethods.php';

use Webactueel\WordPressConnector\Adapters\CentralDraftTitleTransactionMethods;

const ARRAY_A = 'ARRAY_A';

final class DraftFixtureDb {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $options = 'wp_options';
    public string $terms = 'wp_terms';
    public string $term_taxonomy = 'wp_term_taxonomy';
    public string $term_relationships = 'wp_term_relationships';
    public int $connection = 11;
    public int $timeout = 50;
    public bool $active = false;
    public bool $locked = false;
    public string $autocommit = '1';
    public string $engine = 'InnoDB';
    public string $fault = '';
    public string $editLock = '';
    public int $writes = 0;
    public int $claims = 0;
    public array $commands = array();
    public array $row = array('ID' => '41', 'post_type' => 'post', 'post_status' => 'draft', 'post_password' => '', 'post_title' => 'Original', 'post_content' => 'Keep this', 'post_modified' => 'old', 'post_modified_gmt' => 'old');
    private array $saved = array();

    public function prepare(string $sql, ...$args): string {
        return preg_replace_callback('/%[ids]/', static function (array $m) use (&$args): string {
            return (string) array_shift($args);
        }, $sql);
    }
    public function get_row(string $sql, $format): ?array {
        if (strpos($sql, 'SELECT CONNECTION_ID()') === 0) {
            return array('connection_id' => (string) $this->connection, 'in_transaction' => $this->active ? '1' : '0', 'autocommit' => $this->autocommit, 'lock_wait_timeout' => (string) $this->timeout);
        }
        if (strpos($sql, 'SELECT * FROM wp_posts WHERE ID = 41') !== 0) {
            throw new LogicException('Unexpected draft-row query');
        }
        if (strpos($sql, 'FOR UPDATE') !== false) {
            if (!$this->active || $this->timeout !== 1 || $this->fault === 'lock') {
                return null;
            }
            $this->locked = true;
        }
        return $this->row;
    }
    public function get_var(string $sql): string {
        if (strpos($sql, 'SELECT ENGINE FROM information_schema.TABLES') !== 0) {
            throw new LogicException('Unexpected engine query');
        }
        return $this->engine;
    }
    public function query(string $sql) {
        $this->commands[] = $sql;
        if (strpos($sql, 'SET SESSION innodb_lock_wait_timeout = ') === 0) {
            $value = (int) substr($sql, strlen('SET SESSION innodb_lock_wait_timeout = '));
            if ($value === 50 && $this->fault === 'restore') {
                return false;
            }
            $this->timeout = $value;
            return 0;
        }
        if ($sql === 'SET SESSION autocommit = 1') {
            if ($this->active) { throw new LogicException('Autocommit restoration would commit a transaction'); }
            $this->autocommit = '1';
            return 0;
        }
        if ($sql === 'START TRANSACTION') {
            $this->saved = $this->row;
            $this->active = true;
            return $this->fault === 'start' ? false : 0;
        }
        if ($sql === 'COMMIT') {
            if ($this->fault === 'commit') {
                return false;
            }
            if ($this->fault === 'commit_uncertain') {
                $this->active = $this->locked = false;
                ++$this->connection;
                return 0;
            }
            $this->active = $this->locked = false;
            return 0;
        }
        if ($sql === 'ROLLBACK') {
            if ($this->fault === 'rollback') {
                return false;
            }
            $this->row = $this->saved;
            $this->active = $this->locked = false;
            return 0;
        }
        throw new LogicException('Unexpected transaction command');
    }
}
function wp_cache_delete($id, $group): bool { return true; }
function get_post_meta($id, $key, $single): string { return $GLOBALS['wpdb']->editLock; }
function wp_slash($value) { return $value; }
function is_wp_error($value): bool { return false; }
function wp_update_post(array $payload, bool $returnError): int {
    $db = $GLOBALS['wpdb'];
    if (!$db->locked || !$db->active || $db->timeout !== 1 || array_keys($payload) !== array('ID', 'post_title', 'edit_date')) {
        throw new LogicException('Mutation did not hold the expected lock or changed the write contract');
    }
    ++$db->writes;
    if ($db->fault === 'native_write') {
        return 0;
    }
    $db->row['post_title'] = $payload['post_title'];
    $db->row['post_modified'] = 'new';
    if (in_array($db->fault, array('hook', 'rollback'), true)) {
        $db->row['post_content'] = 'Unexpected hook mutation';
    }
    if ($db->fault === 'autocommit') { $db->autocommit = '0'; }
    if ($db->fault === 'reconnect') {
        ++$db->connection;
        $db->active = $db->locked = false;
    }
    return $payload['ID'];
}
final class DraftFixturePort {
    use CentralDraftTitleTransactionMethods;
    private static function claims(array $context, int $id): array {
        $db = $GLOBALS['wpdb'];
        ++$db->claims;
        return $db->fault === 'revoked' && $db->claims > 1 ? array() : array('post_id' => $id);
    }
    private static function snapshot(array $row): string { return hash('sha256', json_encode($row)); }
    public function run(array $backup, string $title = 'Changed'): void { $this->apply_locked(41, $title, $backup, array()); }
    public function backup(): array { $row = self::row(41); return array('snapshot' => self::snapshot($row), 'title' => $row['post_title'], 'claims' => array('post_id' => 41)); }
}
function need(bool $condition, string $name): void {
    if (!$condition) { throw new LogicException('Failed: ' . $name); }
}
function fixture(string $fault = ''): array {
    $GLOBALS['wpdb'] = $db = new DraftFixtureDb();
    $db->fault = $fault;
    $port = new DraftFixturePort();
    return array($db, $port, $port->backup());
}
function denied(DraftFixturePort $port, array $backup): void {
    try { $port->run($backup); }
    catch (RuntimeException $e) { return; }
    throw new LogicException('Expected fail-closed transaction');
}
function clean(DraftFixtureDb $db): void {
    need(!$db->active && !$db->locked && $db->timeout === 50 && $db->autocommit === '1', 'session restored');
}
$count = 0;
list($db, $port, $backup) = fixture();
$port->run($backup);
need($db->row['post_title'] === 'Changed' && $db->row['post_content'] === 'Keep this' && $db->writes === 1, 'native write and readback');
clean($db); ++$count;
$port->run($port->backup(), 'Original');
need($db->row['post_title'] === 'Original', 'separate exact restoration'); clean($db); ++$count;
foreach (array('lock', 'start', 'native_write', 'hook', 'revoked', 'commit', 'autocommit') as $fault) {
    list($db, $port, $backup) = fixture($fault);
    denied($port, $backup);
    need($db->row['post_title'] === 'Original' && $db->row['post_content'] === 'Keep this', 'rollback ' . $fault);
    need(in_array('ROLLBACK', $db->commands, true), 'rollback executed ' . $fault);
    clean($db); ++$count;
}
list($db, $port, $backup) = fixture();
$db->row['post_content'] = 'Concurrent edit';
denied($port, $backup); need($db->writes === 0 && $db->row['post_content'] === 'Concurrent edit', 'stale snapshot denied'); clean($db); ++$count;
list($db, $port, $backup) = fixture();
$db->editLock = time() . ':123';
denied($port, $backup); need($db->writes === 0, 'active editor denied'); clean($db); ++$count;
list($db, $port, $backup) = fixture();
$db->engine = 'MyISAM';
denied($port, $backup); need($db->commands === array() && $db->writes === 0, 'nontransactional table denied'); clean($db); ++$count;
list($db, $port, $backup) = fixture();
$db->active = true;
denied($port, $backup); need($db->commands === array() && $db->active, 'preexisting transaction untouched'); ++$count;
list($db, $port, $backup) = fixture();
$db->autocommit = '0';
denied($port, $backup); need($db->commands === array() && $db->writes === 0, 'unsupported session denied'); ++$count;
foreach (array('reconnect', 'commit_uncertain') as $fault) {
    list($db, $port, $backup) = fixture($fault);
    denied($port, $backup);
    need(!in_array('ROLLBACK', $db->commands, true), 'no rollback on replacement connection ' . $fault);
    if ($fault === 'reconnect') { need(!in_array('COMMIT', $db->commands, true), 'no commit after reconnect'); }
    ++$count;
}
list($db, $port, $backup) = fixture('restore');
denied($port, $backup); need($db->row['post_title'] === 'Changed' && !$db->active, 'cleanup failure never reported as verified success'); ++$count;
list($db, $port, $backup) = fixture('rollback');
denied($port, $backup); need($db->active && in_array('ROLLBACK', $db->commands, true), 'rollback failure reported, not success'); ++$count;
echo 'Native draft-title transaction contract PASS (' . $count . " scenarios)\n";
