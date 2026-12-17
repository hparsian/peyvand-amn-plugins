<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH','/');
require __DIR__ . '/../plugins/gemini-site-operator/includes/class-gso-support.php';
class GSO_SEO{static function plugin(){return 'none';} static function write_key($k){return '_gso_meta_title';} static function length($s){return strlen($s);}}
class GSO_Logger{static function log(...$args){}}
function is_ssl(){return true;}
function current_user_can($c,...$a){return true;}
function get_post($i){return (object)['post_status'=>$i===1?'publish':'private','post_password'=>'','post_type'=>'post'];}
function get_the_title($i){return 'page';}
function get_permalink($i){return 'link';}
function esc_html($s){return htmlspecialchars($s);}
function esc_attr($s){return htmlspecialchars($s);}
function esc_url($s){return $s;}
function admin_url($s){return $s;}
function clean_post_cache($i){}
function wp_die($s){throw new Exception($s);}
function absint($s){return abs((int)$s);}
function wp_nonce_field($s,...$a){$GLOBALS['nonce']=$s;}
function check_admin_referer($s,$n){if($s!==$_POST[$n])wp_die('stale');}
function submit_button(...$a){}
function wp_slash($s){return $s;}
function wp_unslash($s){return $s;}
function sanitize_text_field($s){return trim($s);}
function get_post_meta($i,$k,$single){return $single?($GLOBALS['m'][$k]??''):(isset($GLOBALS['m'][$k])?[$GLOBALS['m'][$k]]:[]);}
function update_post_meta($i,$k,$v,...$a){$GLOBALS['m'][$k]=$v;return true;}
function add_post_meta($i,$k,$v,...$a){return update_post_meta($i,$k,$v);}
function delete_post_meta($i,$k,...$a){unset($GLOBALS['m'][$k]);return true;}
function runstep($step,$id='1',$value='new'){
 $_POST=['page_id'=>$id,'field'=>'title','kind'=>'title','target'=>$id,'step'=>$step,'proposal'=>$value,'gso_support_nonce'=>$step==='open'?'gso_support_open':$GLOBALS['nonce']];
 ob_start();try{GSO_Support::render();}finally{ob_end_clean();}
}
function reject($step,$id='1',$v='new'){try{runstep($step,$id,$v);}catch(Exception $e){return;}throw new Exception('expected rejection');}
reject('open','2');
$key='_gso_meta_title';
foreach([null,'old'] as $old){
 $m=isset($old)?[$key=>$old]:[];
 runstep('open');runstep('preview');reject('apply','1','tamper');
 $m[$key]='changed';reject('apply');$m=isset($old)?[$key=>$old]:[];
 runstep('apply');if($m[$key]!=='new')throw new Exception('apply');
 runstep('open');runstep('undo');if(($m[$key]??null)!==$old)throw new Exception('undo');
}
echo 'PASS private, stale, tampering, insert, edit, undo';
