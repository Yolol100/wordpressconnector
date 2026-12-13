<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('WEBACTUEEL_DOCKER_QA')!=='1')exit(1);
$_SERVER['HTTP_HOST']='qa.invalid';$_SERVER['REQUEST_URI']='/';$_SERVER['REMOTE_ADDR']='127.0.0.1';
require '/var/www/html/wp-load.php';
if(get_bloginfo('name')!=='Webactueel Docker QA'||wp_parse_url(home_url(),PHP_URL_HOST)!=='qa.invalid')exit(3);
wp_set_current_user(1);
$pass=[];$fail=[];$formId=0;$keyId=null;
function check($v,string $n):void{global $pass,$fail;if($v)$pass[]=$n;else $fail[]=$n;}
function calltool(string $key,string $name,array $args=[]):array{
 $ch=curl_init('http://127.0.0.1/?rest_route=/cowboy-mcp/v1/endpoint');
 $headers=['Host: qa.invalid','Content-Type: application/json','Accept: application/json, text/event-stream','Authorization: Bearer '.$key,'MCP-Protocol-Version: 2025-11-25'];
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>(object)$args]],JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);
 $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 $json=is_string($raw)?json_decode($raw,true):null;
 if(!is_array($json)&&is_string($raw))foreach(explode("\n",$raw)as $line){if(str_starts_with($line,'data: ')){$json=json_decode(substr($line,6),true);if(is_array($json)&&isset($json['id']))break;}}
 $result=$json['result']??[];$data=json_decode($result['content'][0]['text']??'',true);
 return ['ok'=>$status===200&&isset($json['result'])&&empty($result['isError']),'data'=>is_array($data)?$data:[]];
}
try{
 check(defined('WPCF7_VERSION')&&WPCF7_VERSION==='6.2.0'&&class_exists('WPCF7_ContactForm'),'cf7_native_version');
 $form=WPCF7_ContactForm::get_template(['title'=>'Disposable WA form fixture']);
 $props=$form->get_properties();
 $props['form']='[email* your-email] [text your-name "PRIVATE_FIXTURE_DEFAULT"] [select topic "SECRET_OPTION"] [submit "Send"]';
 $form->set_properties($props);
 $formId=(int)$form->save();
 check($formId>0&&get_post_type($formId)==='wpcf7_contact_form','cf7_native_form_persisted');
 if($formId<=0)throw new RuntimeException('Cannot create fixture');
 $generated=Cowboy_MCP_Auth::generate_key('Disposable forms QA',['mode'=>'read_only']);
 $key=$generated['key'];$keyId=$generated['id'];
 $r=calltool($key,'wp_forms_get_inventory');
 check($r['ok']&&($r['data']['providers']['cf7']??false)===true&&($r['data']['flamingo_available']??true)===false,'cf7_native_inventory');
 $r=calltool($key,'wp_cf7_list_forms',['limit'=>100]);
 check($r['ok']&&in_array($formId,array_column($r['data']['forms']??[],'id'),true),'cf7_native_list');
 $r=calltool($key,'wp_cf7_get_schema',['form_id'=>$formId]);
 $fields=array_column($r['data']['fields']??[],null,'name');
 check($r['ok']&&($fields['your-email']['type']??null)==='email'&&($fields['your-email']['required']??false)===true,'cf7_native_required_field');
 check(($fields['your-name']['required']??true)===false&&($fields['topic']['type']??null)==='select','cf7_native_optional_fields');
 check(!str_contains(json_encode($r),'PRIVATE_FIXTURE_DEFAULT')&&!str_contains(json_encode($r),'SECRET_OPTION'),'cf7_native_no_field_values');
 check(!calltool($key,'wp_cf7_get_schema',['form_id'=>(string)$formId])['ok'],'cf7_native_exact_target');
 $draft=wp_insert_post(['post_type'=>'page','post_title'=>'Disposable non-form','post_status'=>'draft'],true);
 if(!is_wp_error($draft)&&$draft){
  try{check(!calltool($key,'wp_cf7_get_schema',['form_id'=>$draft])['ok'],'cf7_native_wrong_type');}finally{wp_delete_post($draft,true);}
 }else $fail[]='wrong_type_fixture';
} catch(Throwable $e){$fail[]='exception:'.get_class($e).':'.$e->getMessage();}
finally{if($keyId!==null)Cowboy_MCP_Auth::revoke_key($keyId);if($formId>0)wp_delete_post($formId,true);}
check($formId>0&&!get_post($formId),'cf7_native_fixture_cleanup');
echo json_encode(['suite'=>'native-cf7','checks_passed'=>count($pass),'passed'=>$pass,'failed'=>$fail],JSON_THROW_ON_ERROR).PHP_EOL;
exit($fail?1:0);
