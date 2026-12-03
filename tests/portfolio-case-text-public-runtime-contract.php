<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
class WP_Post {
    public int $ID; public string $post_type='post'; public string $post_status; public string $post_password=''; public string $post_content;
    public function __construct(int $id,string $status='draft',string $content='old intro'){ $this->ID=$id;$this->post_status=$status;$this->post_content=$content; }
}
$GLOBALS['pct_post']=new WP_Post(5104,'draft','old intro');
$GLOBALS['pct_fields']=array('field_69deb8ddbcd8d'=>'old problem','field_69deb8e4bcd8e'=>'old solution');
function get_post($id){ return (int)$id===5104 ? clone $GLOBALS['pct_post'] : null; }
function current_user_can($cap,...$args){ return 'edit_post'===$cap; }
function acf_get_field_groups($args=array()){ return array(array('key'=>'group_portfolio','ID'=>555)); }
function acf_get_field($key){
    $m=array(
      'field_69deb8ddbcd8d'=>array('key'=>'field_69deb8ddbcd8d','name'=>'description_1','type'=>'wysiwyg','parent'=>555),
      'field_69deb8e4bcd8e'=>array('key'=>'field_69deb8e4bcd8e','name'=>'description_2','type'=>'wysiwyg','parent'=>555),
    ); return $m[$key]??null;
}
function get_field($key,$postId,$format=false){ return $GLOBALS['pct_fields'][$key]??null; }
function update_field($key,$value,$postId){ $GLOBALS['pct_fields'][$key]=$value; return true; }
function wp_update_post($data,$wpError=false){ $GLOBALS['pct_post']->post_content=(string)$data['post_content']; return (int)$data['ID']; }
function is_wp_error($value){ return false; }
function wp_json_encode($value){ return json_encode($value); }
$GLOBALS['pct_options'] = array();
function get_option($key,$default=false){
    return array_key_exists((string)$key, $GLOBALS['pct_options'])
        ? $GLOBALS['pct_options'][(string)$key] : $default;
}
function update_option($key,$value,$autoload=null){
    $old = get_option($key, null);
    $GLOBALS['pct_options'][(string)$key] = $value;
    return $old !== $value;
}
function delete_option($key){
    if(!array_key_exists((string)$key, $GLOBALS['pct_options'])) return false;
    unset($GLOBALS['pct_options'][(string)$key]);
    return true;
}
function add_option($key,$value,$deprecated='',$autoload=false){
    if(array_key_exists((string)$key, $GLOBALS['pct_options'])) return false;
    $GLOBALS['pct_options'][(string)$key] = $value;
    return true;
}
function wp_cache_delete($key,$group=''){ return true; }

function maybe_serialize($value) { return is_array($value) ? serialize($value) : (string)$value; }

final class PortfolioCaseOptionDb {
    public string $options = 'wp_options';
    public bool $errors_suppressed = false;
    public function suppress_errors($value = true): bool {
        $old = $this->errors_suppressed;
        $this->errors_suppressed = (bool)$value;
        return $old;
    }
    public function insert($table, $data, $format = null) {
        if ($table !== $this->options || ($data['autoload'] ?? null) !== 'no'
            || $format !== array('%s', '%s', '%s') || !$this->errors_suppressed) {
            throw new RuntimeException('Invalid atomic option insert.');
        }
        $name = $data['option_name'];
        if (array_key_exists($name, $GLOBALS['pct_options'])) return false;
        $raw = $data['option_value'];
        if (!is_string($raw)) throw new RuntimeException('Option value must be serialized.');
        $GLOBALS['pct_options'][$name] = strpos($raw, 'a:') === 0 ? unserialize($raw, array('allowed_classes'=>false)) : $raw;
        return 1;
    }
    public function delete($table, $where, $format = null): int {
        $name = (string) ($where['option_name'] ?? '');
        if (get_option($name, null) !== ($where['option_value'] ?? null)) return 0;
        delete_option($name);
        return 1;
    }
    public function update($table, $data, $where, $format = null, $whereFormat = null): int {
        $name = (string) ($where['option_name'] ?? '');
        if (get_option($name, null) !== ($where['option_value'] ?? null)) return 0;
        update_option($name, $data['option_value']);
        return 1;
    }
}
$GLOBALS['wpdb'] = new PortfolioCaseOptionDb();

$root=dirname(__DIR__);
require_once $root.'/plugin/wordpressconnector/includes/Support/class-json.php';
require_once $root.'/plugin/wordpressconnector/includes/Support/class-fingerprint.php';
require_once $root.'/plugin/wordpressconnector/includes/Security/class-policy.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-request.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-result.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-snapshotstore.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-processedstore.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-registry.php';
require_once $root.'/plugin/wordpressconnector/includes/Adapters/class-portfoliostatsadapter.php';
require_once $root.'/plugin/wordpressconnector/includes/Runtime/class-runner.php';

use Webactueel\WordPressConnector\Adapters\PortfolioStatsAdapter;
use Webactueel\WordPressConnector\Runtime\ProcessedStore;
use Webactueel\WordPressConnector\Runtime\Registry;
use Webactueel\WordPressConnector\Runtime\Request;
use Webactueel\WordPressConnector\Runtime\Runner;
use Webactueel\WordPressConnector\Runtime\SnapshotStore;
use Webactueel\WordPressConnector\Security\Policy;

Policy::setPublicRepositoryContext(true);
$registry=new Registry(); (new PortfolioStatsAdapter())->register($registry);
$runner=new Runner($registry,new SnapshotStore(),new ProcessedStore());
$payload=array('post_id'=>5104,'content'=>'new intro','description_1'=>'new problem','description_2'=>'new solution');
$dry=$runner->run(Request::fromArray(array('version'=>1,'request_id'=>'portfolio-case-text-dry-0001','action'=>'portfolio.case_text_update','dry_run'=>true,'confirm'=>false,'payload'=>$payload)));
if(empty($dry['ok']) || empty($dry['data']['current_state_token'])) { fwrite(STDERR,"dry run failed: " . (string)($dry['error'] ?? 'unknown') . "\n"); exit(1); }
$fingerprint=Webactueel\WordPressConnector\Support\Fingerprint::make(array('content'=>'old intro','description_1'=>'old problem','description_2'=>'old solution'));
$live=$runner->run(Request::fromArray(array('version'=>1,'request_id'=>'portfolio-case-text-live-0001','action'=>'portfolio.case_text_update','dry_run'=>false,'confirm'=>true,'expected_fingerprint'=>$fingerprint,'payload'=>$payload)));
if(empty($live['ok']) || $GLOBALS['pct_post']->post_content!=='new intro' || $GLOBALS['pct_fields']['field_69deb8ddbcd8d']!=='new problem' || $GLOBALS['pct_fields']['field_69deb8e4bcd8e']!=='new solution') { fwrite(STDERR,"live update failed\n"); exit(1); }
echo "portfolio case text contract OK\n";
