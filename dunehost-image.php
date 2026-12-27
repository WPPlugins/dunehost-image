<?php
/**
 * Plugin Name: DuneHost Image
 * Plugin URI: https://dune.host/plugins/image/
 * Description: Local, credit-free image optimization for WordPress. Automatically resizes oversized JPEG/PNG uploads, converts them to AVIF/WebP with fallback, preserves originals, and bulk-optimizes existing media with detailed reporting.
 * Version: 1.0.1
 * Author: DuneHost
 * Author URI: https://dune.host/
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Domain Path: /languages
 * Text Domain: dunehost-image
 */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/includes/class-dune-image-reference-journal.php';
require_once __DIR__ . '/includes/class-dune-image-encoding.php';
require_once __DIR__ . '/includes/class-dune-image-private-storage.php';

class Dune_Image_Optimizer {
    const VERSION='1.0.1'; const OPTION_KEY='dune_image_optimizer_settings'; const META='_dune_image_optimizer_result'; const SWEEP_JOB_OPTION='dune_image_optimizer_sweep_job'; const AUDIT_JOB_OPTION='dune_image_optimizer_site_audit_job';
    private static $instance=null; private $processing=false;
    public static function instance(){ return self::$instance ?: (self::$instance=new self()); }
    protected function __construct(){
        register_activation_hook(__FILE__,[$this,'activate']);
        add_action('admin_menu',[$this,'admin_menu']); add_action('admin_menu',[$this,'normalize_dunehost_menu_labels'],PHP_INT_MAX); add_action('admin_init',[$this,'register_settings']);
        add_action('admin_post_dunehost_image_download_originals',[$this,'download_originals']);
        add_action('admin_post_dunehost_image_delete_originals',[$this,'delete_originals']);
        add_action('admin_post_dunehost_image_clear_reference_notices',[$this,'clear_reference_notices']);
       
       
        add_action('admin_enqueue_scripts',[$this,'enqueue_admin_assets']);
        add_filter('big_image_size_threshold',[$this,'big_image_threshold'],20,4);
        add_filter('wp_handle_upload_prefilter',[$this,'upload_prefilter']);
        add_filter('image_editor_output_format',[$this,'output_format'],20,3);
        add_filter('wp_editor_set_quality',[$this,'image_quality'],20,3);
        add_filter('wp_generate_attachment_metadata',[$this,'auto_optimize_metadata'],99,3);
        add_action('wp_ajax_dunehost_image_scan_library',[$this,'ajax_scan_library']);
        add_action('wp_ajax_dunehost_image_optimize_one',[$this,'ajax_optimize_one']);
        add_action('wp_ajax_dunehost_image_optimize_batch',[$this,'ajax_optimize_batch']);
        add_action('wp_ajax_dunehost_image_reopt_scan',[$this,'ajax_reopt_scan']);
        add_action('wp_ajax_dunehost_image_reopt_one',[$this,'ajax_reopt_one']);
    }
    public function activate(){ if(false===get_option(self::OPTION_KEY,false)) add_option(self::OPTION_KEY,$this->defaults(),'','no'); }
    protected function defaults(){ return ['max_dimension'=>1920,'preferred_format'=>'avif','avif_quality'=>70,'webp_quality'=>82,'auto_upload'=>1]; }
    protected function settings(){ return wp_parse_args(get_option(self::OPTION_KEY,[]),$this->defaults()); }
    public function register_settings(){ register_setting('dune_image_optimizer_group',self::OPTION_KEY,['type'=>'array','sanitize_callback'=>[$this,'sanitize_settings'],'default'=>$this->defaults()]); }
    public function sanitize_settings($i){ $d=$this->defaults(); return ['max_dimension'=>isset($i['max_dimension'])?max(800,min(4096,absint($i['max_dimension']))):$d['max_dimension'],'preferred_format'=>isset($i['preferred_format'])&&'webp'===sanitize_key($i['preferred_format'])?'webp':'avif','avif_quality'=>isset($i['avif_quality'])?max(35,min(95,absint($i['avif_quality']))):70,'webp_quality'=>isset($i['webp_quality'])?max(40,min(100,absint($i['webp_quality']))):82,'auto_upload'=>!empty($i['auto_upload'])?1:0]; }
    public function admin_menu(){
        global $menu;
        $dune_exists=false;
        foreach((array)$menu as $item){ if(isset($item[2]) && 'dune'===$item[2]){ $dune_exists=true; break; } }
        if(!$dune_exists){
            add_menu_page('DuneHost','DuneHost','manage_options','dune',[$this,'overview_page'],'dashicons-performance',81);
        }
        add_submenu_page('dune',__( 'DuneHost Image', 'dunehost-image' ),__( 'Images', 'dunehost-image' ),'manage_options','dunehost-image',[$this,'settings_page']);
        if(!$dune_exists){
            global $submenu;
            if(isset($submenu['dune'][0])) $submenu['dune'][0][0]=__( 'Overview', 'dunehost-image' );
        }
    }
    public function normalize_dunehost_menu_labels(){
        global $menu,$submenu;
        if(is_array($menu)){
            foreach($menu as &$item){
                if(isset($item[2]) && 'dune'===$item[2]){ $item[0]='DuneHost'; $item[3]='DuneHost'; break; }
            }
            unset($item);
        }
        if(!empty($submenu['dune']) && is_array($submenu['dune'])){
            foreach($submenu['dune'] as &$entry){
                $slug=isset($entry[2])?(string)$entry[2]:'';
                if('dune'===$slug) $entry[0]=__( 'Overview', 'dunehost-image' );
                if('dunehost-image'===$slug) $entry[0]=__( 'Images', 'dunehost-image' );
            }
            unset($entry);
        }
    }
    public function big_image_threshold($t,$s,$f,$id){ return !empty($this->settings()['auto_upload'])?(int)$this->settings()['max_dimension']:$t; }
    /** Reject JPEG/PNG decompression bombs at upload, before WordPress or Dune decodes them. */
    public function upload_prefilter($file){
        if(!is_array($file)||empty($file['tmp_name'])||!empty($file['error']))return $file;
        $info=@getimagesize($file['tmp_name']);
        if(!is_array($info)||!in_array($info['mime']??'',['image/jpeg','image/png'],true))return $file;
        $check=Dune_Image_Encoding::preflight($file['tmp_name']);
        if(is_wp_error($check))$file['error']=$check->get_error_message();
        return $file;
    }
    protected function supports_mime($m){
        if (!function_exists('wp_image_editor_supports') || !wp_image_editor_supports(['mime_type'=>$m])) return false;
        // WordPress can report GD's AVIF capability even when its preferred Imagick
        // editor lacks the AVIF encoder and silently falls back to JPEG output.
        if ($m === 'image/avif') return Dune_Image_Encoding::avif_encoder_available();
        return true;
    }
    protected function target_mimes(){ $s=$this->settings(); $out=[]; if('avif'===$s['preferred_format']&&$this->supports_mime('image/avif'))$out[]='image/avif'; if($this->supports_mime('image/webp'))$out[]='image/webp'; if('webp'===$s['preferred_format']&&$this->supports_mime('image/avif'))$out[]='image/avif'; return array_values(array_unique($out)); }
    public function output_format($formats,$filename,$mime){
        // WordPress may convert the *primary uploaded file* before the
        // wp_generate_attachment_metadata hook runs. A global JPEG→WebP mapping
        // caused us to record that intermediate WebP as the preserved original.
        // Apply Dune's format policy only while WE regenerate metadata for the
        // already-created, separately verified optimized candidate.
        if(!$this->processing || !in_array($mime,['image/jpeg','image/png'],true))return $formats;
        $targets=$this->target_mimes();
        if($targets){$formats['image/jpeg']=$targets[0];$formats['image/png']=$targets[0];}
        return $formats;
    }
    /** Only the actual, canonical JPEG/PNG is eligible as an original. */
    protected function verified_original_source($path,$mime){
        if(!in_array($mime,['image/jpeg','image/png'],true) || !$this->safe_uploads_image($path))return false;
        if(!is_file($path)||is_link($path))return false;
        $real_mime=wp_get_image_mime($path);
        return $real_mime===$mime;
    }

    public function image_quality($q,$mime,$size){$s=$this->settings(); if('image/avif'===$mime)return(int)$s['avif_quality']; if('image/webp'===$mime)return(int)$s['webp_quality']; return $q;}
    protected function ext_for_mime($m){return 'image/avif'===$m?'avif':('image/webp'===$m?'webp':'');}
    protected function ids(){return get_posts(['post_type'=>'attachment','post_status'=>'inherit','post_mime_type'=>['image/jpeg','image/png'],'fields'=>'ids','posts_per_page'=>-1,'orderby'=>'ID','order'=>'ASC']);}
    protected function result($status,$message,$extra=[]){return array_merge(['status'=>$status,'message'=>$message],$extra);}
    protected function source_baseline_bytes($source,$id=0){
        $best=is_file($source)?(int)filesize($source):0;
        if($id){$m=wp_get_attachment_metadata($id);if(is_array($m)&&!empty($m['original_image'])){$candidate=wp_normalize_path(trailingslashit(dirname($source)).$m['original_image']);if(is_file($candidate))$best=max($best,(int)filesize($candidate));}}
        if(preg_match('/-scaled\.(jpe?g|png)$/i',$source,$mm)){$candidate=preg_replace('/-scaled(?=\.(?:jpe?g|png)$)/i','',$source);if(is_file($candidate))$best=max($best,(int)filesize($candidate));}
        return $best;
    }

    /** Protect attachments against a failed final metadata write or incomplete restoration. */
    protected function attachment_commit_held(){
        return false !== get_option('dune_image_optimizer_commit_hold',false);
    }
    protected function attachment_metadata_committed($id,$metadata){
        // WordPress can return false for an unchanged value, so verify the persisted record.
        wp_update_attachment_metadata($id,$metadata);
        return wp_get_attachment_metadata($id) === $metadata;
    }
    protected function rollback_attachment_commit($id,$oldfile,$oldmime,$oldmetadata,$candidate){
        update_attached_file($id,$oldfile);
        wp_update_post(['ID'=>$id,'post_mime_type'=>$oldmime],true);
        if(is_array($oldmetadata)) wp_update_attachment_metadata($id,$oldmetadata);
        else delete_post_meta($id,'_wp_attachment_metadata');
        $restored = get_attached_file($id)===$oldfile
            && get_post_mime_type($id)===$oldmime
            && wp_get_attachment_metadata($id)===$oldmetadata;
        if(!$restored){
            // Keep the generated candidate for possible recovery if its DB pointer remains live.
            update_option('dune_image_optimizer_commit_hold',[
                'attachment_id'=>(int)$id, 'time'=>time(), 'old_file'=>$oldfile,
                'candidate_file'=>$candidate, 'reason'=>'attachment_rollback_unverified'
            ],false);
            return false;
        }
        if(is_string($candidate)&&$candidate!==''&&!is_link($candidate)
            && is_file($candidate)&&get_attached_file($id)!==$candidate) wp_delete_file($candidate);
        return true;
    }
    /** Snapshot only derivative files in the newly encoded image's exact filename family.
     * Never consider the source, previously attached files or unrelated media for removal.
     */
    protected function candidate_derivative_inventory($candidate){
        if(!$this->safe_uploads_image($candidate))return new WP_Error('dunehost_image_derivative_scope','Candidate path is not a verified uploads image.');
        $directory=dirname($candidate);$stem=pathinfo($candidate,PATHINFO_FILENAME);
        if($stem===''||!is_dir($directory)||is_link($directory))return new WP_Error('dunehost_image_derivative_scope','Invalid candidate directory.');
        // Escape glob special characters in any user-provided source filename.
        $prefix=str_replace(['\\','*','?','[',']'],['\\\\','\\*','\\?','\\[','\\]'],$stem);
        $files=glob($directory.DIRECTORY_SEPARATOR.$prefix.'-*');
        if($files===false||count($files)>256)return new WP_Error('dunehost_image_derivative_inventory','Derivative inventory unavailable or unexpectedly large.');
        $inventory=[];$canonical=realpath($directory);
        if(!$canonical)return new WP_Error('dunehost_image_derivative_scope','Candidate directory cannot be resolved.');
        foreach($files as $path){
            $name=basename($path);
            if(!preg_match('/^'.preg_quote($stem,'/').'-[a-zA-Z0-9_-]{1,100}\.(?:jpe?g|png|webp|avif)$/iD',$name)
                ||is_link($path)||!is_file($path)||realpath(dirname($path))!==$canonical
                ||!$this->safe_uploads_image($path))return new WP_Error('dunehost_image_derivative_unknown','Unexpected file found in derivative namespace.');
            $stat=@lstat($path);$hash=@hash_file('sha256',$path);
            if(!$stat||($stat['mode']&0170000)!==0100000||!is_string($hash))
                return new WP_Error('dunehost_image_derivative_inventory','Cannot fingerprint image derivative.');
            $inventory[$path]=[$stat['dev'],$stat['ino'],$hash];
        }
        return $inventory;
    }
    protected function retain_cleanup_hold($id,$candidate,$reason){
        update_option('dune_image_optimizer_commit_hold',[
            'attachment_id'=>(int)$id,'time'=>time(),'candidate_file'=>$candidate,'reason'=>$reason
        ],false);
        return false;
    }
    /** After a VERIFIED attachment rollback, remove only files created by that attempt.
     * On incomplete or conflicting evidence, retain files and block subsequent writes.
     */
    protected function finish_failed_candidate($id,$oldfile,$oldmime,$oldmeta,$candidate,$before){
        $restored=$this->rollback_attachment_commit($id,$oldfile,$oldmime,$oldmeta,$candidate);
        if(!$restored)return false;
        if(is_wp_error($before))return $this->retain_cleanup_hold($id,$candidate,'derivative_baseline_unavailable');
        $after=$this->candidate_derivative_inventory_for_missing_candidate($candidate);
        if(is_wp_error($after))return $this->retain_cleanup_hold($id,$candidate,'derivative_inventory_incomplete');
        foreach($before as $path=>$signature){
            if(!isset($after[$path])||$after[$path]!==$signature)
                return $this->retain_cleanup_hold($id,$candidate,'existing_derivative_changed');
        }
        $created=array_diff_key($after,$before);
        // The old attachment was restored; never unlink anything if the pointer changed.
        if(get_attached_file($id)!==$oldfile || get_post_mime_type($id)!==$oldmime || wp_get_attachment_metadata($id)!==$oldmeta)
            return $this->retain_cleanup_hold($id,$candidate,'attachment_changed_during_cleanup');
        foreach($created as $path=>$signature){
            if(is_link($path)||!is_file($path)||!$this->safe_uploads_image($path))
                return $this->retain_cleanup_hold($id,$candidate,'unsafe_generated_derivative');
            $stat=@lstat($path);$hash=@hash_file('sha256',$path);
            if(!$stat||[$stat['dev'],$stat['ino'],$hash]!==$signature||!wp_delete_file($path)||file_exists($path))
                return $this->retain_cleanup_hold($id,$candidate,'generated_derivative_cleanup_failed');
        }
        return true;
    }
    /** Works after rollback already removed the candidate main file. */
    protected function candidate_derivative_inventory_for_missing_candidate($candidate){
        if(!is_string($candidate)||$candidate===''||is_link($candidate))
            return new WP_Error('dunehost_image_derivative_scope','Unsafe candidate filename.');
        // Temporarily validate the canonical directory using the site uploads root.
        $uploads=wp_upload_dir();$root=!empty($uploads['basedir'])?realpath($uploads['basedir']):false;
        $dir=realpath(dirname($candidate));$name=basename($candidate);
        if(!$root||!$dir||strpos(wp_normalize_path($dir).'/',trailingslashit(wp_normalize_path($root)))!==0
            ||!preg_match('/^[^\/]+\.(?:webp|avif)$/iD',$name))
            return new WP_Error('dunehost_image_derivative_scope','Candidate directory outside uploads.');
        // Reuse the same inventory routine with a private on-disk candidate guard:
        // a missing candidate is expected after verified rollback, so scan derivatives here.
        $stem=pathinfo($name,PATHINFO_FILENAME);
        $prefix=str_replace(['\\','*','?','[',']'],['\\\\','\\*','\\?','\\[','\\]'],$stem);
        $files=glob($dir.DIRECTORY_SEPARATOR.$prefix.'-*');
        if($files===false||count($files)>256)return new WP_Error('dunehost_image_derivative_inventory','Derivative inventory failed.');
        $inventory=[];
        foreach($files as $path){
            if(!preg_match('/^'.preg_quote($stem,'/').'-[a-zA-Z0-9_-]{1,100}\.(?:jpe?g|png|webp|avif)$/iD',basename($path))
                ||is_link($path)||!is_file($path)||!$this->safe_uploads_image($path))
                return new WP_Error('dunehost_image_derivative_unknown','Unexpected derivative path.');
            $stat=@lstat($path);$hash=@hash_file('sha256',$path);
            if(!$stat||($stat['mode']&0170000)!==0100000||!is_string($hash))return new WP_Error('dunehost_image_derivative_inventory','Unverifiable derivative.');
            $inventory[$path]=[$stat['dev'],$stat['ino'],$hash];
        }
        return $inventory;
    }
    protected function optimize_attachment($id,$force=false){
        if($this->attachment_commit_held()) return $this->result('failed','Unresolved image recovery hold; no changes made.');
        $mime=get_post_mime_type($id); if(!in_array($mime,['image/jpeg','image/png'],true))return $this->result('skipped','Unsupported source type.');
        $previous=get_post_meta($id,self::META,true); if(!$force && is_array($previous) && !empty($previous['optimized_file']) && file_exists($previous['optimized_file'])) return $this->result('already','Already optimized.', $previous);
        $source=get_attached_file($id);
        if(!$source||!$this->verified_original_source((string)$source,$mime))
            return $this->result('failed','Cannot verify the genuine JPEG/PNG original; no conversion or provenance update performed.');
        $before=(int)filesize($source); $benefit_before=$this->source_baseline_bytes($source,$id); $targets=$this->target_mimes(); if(!$targets)return $this->result('failed','Server supports neither AVIF nor WebP output.');
        if(!function_exists('wp_get_image_editor'))require_once ABSPATH.'wp-admin/includes/image.php';
        $errors=[]; $saved=null; $used='';
        foreach($targets as $target){
            $editor=Dune_Image_Encoding::editor($source,$target); if(is_wp_error($editor)){ $errors[]=$editor->get_error_message(); continue; }
            $size=$editor->get_size(); $max=(int)$this->settings()['max_dimension'];
            if(!empty($size['width'])&&!empty($size['height'])&&max($size['width'],$size['height'])>$max){ $r=$editor->resize($max,$max,false); if(is_wp_error($r)){$errors[]=$r->get_error_message();continue;} }
            $ext=$this->ext_for_mime($target); $dest=preg_replace('/\.[^.]+$/','',$source).'-dune.'.$ext;
            // Never remove an existing file simply because its name matches our output convention.
            if(file_exists($dest)||is_link($dest))return $this->result('failed','Destination already exists; refusing to overwrite it.');
            $saved=Dune_Image_Encoding::save($editor,$dest,$target);
            if(!is_wp_error($saved)&&!empty($saved['path'])&&$this->safe_uploads_image((string)$saved['path'])){$used=$target;break;}
            $errors[]=is_wp_error($saved)?$saved->get_error_message():'Encoder returned no output.'; $saved=null;
        }
        if(!$saved)return $this->result('failed','Conversion failed: '.implode(' | ',array_unique($errors)));
        $new=$saved['path']; $after=(int)filesize($new);
        // If modern output is perversely larger, keep source and report a legitimate skip.
        if($after >= $before){ wp_delete_file($new); return $this->result('skipped','Optimized file was not smaller than the original.',['before'=>$before,'after'=>$before,'saved'=>0]); }
        $oldmetadata=wp_get_attachment_metadata($id);
        $derivatives_before=$this->candidate_derivative_inventory($new);
        if(is_wp_error($derivatives_before)){ wp_delete_file($new);return $this->result('failed','Unable to establish safe derivative inventory.'); }
        $attached_ok=update_attached_file($id,$new);
        $mime_ok=$attached_ok?wp_update_post(['ID'=>$id,'post_mime_type'=>$used],true):new WP_Error('dunehost_image_commit','Attachment path update failed.');
        if(!$attached_ok||is_wp_error($mime_ok)||get_attached_file($id)!==$new||get_post_mime_type($id)!==$used){
            $restored=$this->finish_failed_candidate($id,$source,$mime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Attachment update failed; original restored and candidate derivatives cleaned.':'Attachment rollback or derivative cleanup unverified; recovery hold created.');
        }
        require_once ABSPATH.'wp-admin/includes/image.php';
        $this->processing=true;
        try{$metadata=wp_generate_attachment_metadata($id,$new);}
        catch(Throwable $e){$metadata=new WP_Error('dunehost_image_metadata','Metadata generation failed.');}
        finally{$this->processing=false;}
        if(is_wp_error($metadata)||!is_array($metadata)||!$metadata){
            $restored=$this->finish_failed_candidate($id,$source,$mime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Metadata regeneration failed; original restored and candidate derivatives cleaned.':'Metadata regeneration or derivative cleanup failed; recovery hold created.');
        }
        if(!$this->attachment_metadata_committed($id,$metadata)){
            $restored=$this->finish_failed_candidate($id,$source,$mime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Metadata could not be committed; original restored and candidate derivatives cleaned.':'Metadata commit or derivative cleanup failed; recovery hold created.');
        }
        update_post_meta($id,'_dune_image_optimizer_original_file',$source);
        $saved_bytes=max(0,$before-$after); $pct=$before?round(($saved_bytes/$before)*100,1):0;
        $benefit_saved=max(0,$benefit_before-$after); $data=['optimized_file'=>$new,'original_file'=>$source,'format'=>$used,'before'=>$before,'benefit_before'=>$benefit_before,'after'=>$after,'saved'=>$benefit_saved,'conversion_saved'=>$saved_bytes,'percent'=>$benefit_before?round(($benefit_saved/$benefit_before)*100,1):$pct,'settings'=>['max_dimension'=>(int)$this->settings()['max_dimension'],'preferred_format'=>$this->settings()['preferred_format'],'avif_quality'=>(int)$this->settings()['avif_quality'],'webp_quality'=>(int)$this->settings()['webp_quality']],'time'=>time()]; update_post_meta($id,self::META,$data);
        return $this->result('optimized',sprintf('Reduced image weight by %s (%s%%).',size_format($benefit_saved,2),$data['percent']),$data);
    }
    public function auto_optimize_metadata($metadata,$id,$context){ if($this->processing||empty($this->settings()['auto_upload'])||'create'!==$context)return $metadata; $mime=get_post_mime_type($id); if(!in_array($mime,['image/jpeg','image/png'],true))return $metadata; $this->processing=true; $r=$this->optimize_attachment($id,false); $this->processing=false; if(in_array($r['status'],['optimized','already'],true)){ $m=wp_get_attachment_metadata($id); return is_array($m)?$m:$metadata; } return $metadata; }
    public function ajax_scan_library(){check_ajax_referer('dunehost_image_bulk','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Permission denied.'],403);$ids=$this->ids();$bytes=0;foreach($ids as$id){$f=get_attached_file($id);if($f&&file_exists($f))$bytes+=(int)filesize($f);}wp_send_json_success(['count'=>count($ids),'bytes'=>$bytes,'human_size'=>size_format($bytes,2),'ids'=>array_values(array_map('absint',$ids))]);}
    public function ajax_optimize_one(){check_ajax_referer('dunehost_image_bulk','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Permission denied.'],403);$id=isset($_POST['attachment_id'])?absint($_POST['attachment_id']):0;if(!$id||'attachment'!==get_post_type($id))wp_send_json_error(['message'=>'Invalid attachment.'],400);$r=$this->optimize_attachment($id,false);wp_send_json_success($r);}
    public function ajax_optimize_batch(){check_ajax_referer('dunehost_image_bulk','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Permission denied.'],403);$raw=isset($_POST['attachment_ids'])?array_map('absint',(array)wp_unslash($_POST['attachment_ids'])):[];$ids=array_slice(array_values(array_filter($raw)),0,3);if(!$ids)wp_send_json_error(['message'=>'No valid attachments supplied.'],400);$out=[];foreach($ids as $id){if('attachment'!==get_post_type($id)){$out[]=['id'=>$id,'status'=>'failed','message'=>'Invalid attachment.'];continue;}$r=$this->optimize_attachment($id,false);$r['id']=$id;$out[]=$r;}wp_send_json_success(['results'=>$out]);}

    protected function reopt_candidate_ids(){
        global $wpdb;$ids=[];$current=$this->settings();// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing attachments by plugin meta key; no core API covers this and results must be current.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing attachments by plugin meta key; no core API covers this and results must be current.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s",self::META),ARRAY_A);
        foreach((array)$rows as $row){$id=(int)$row['post_id'];$d=maybe_unserialize($row['meta_value']);if(!$id||!is_array($d)||empty($d['original_file'])||!$this->verified_original_source((string)$d['original_file'],wp_get_image_mime((string)$d['original_file']))||(string)get_post_meta($id,'_dune_image_optimizer_original_file',true)!==(string)$d['original_file']||!$this->safe_uploads_image((string)get_attached_file($id)))continue;$old=(array)($d['settings']??[]);$same=$old&&(int)($old['max_dimension']??0)===(int)$current['max_dimension']&&(string)($old['preferred_format']??'')===(string)$current['preferred_format']&&(int)($old['avif_quality']??-1)===(int)$current['avif_quality']&&(int)($old['webp_quality']??-1)===(int)$current['webp_quality'];if(!$same)$ids[]=$id;}return $ids;
    }
    public function ajax_reopt_scan(){check_ajax_referer('dunehost_image_bulk','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Permission denied.'],403);$ids=$this->reopt_candidate_ids();wp_send_json_success(['count'=>count($ids),'ids'=>$ids]);}
    /** Resolve stored attachment paths only within the site's canonical uploads root. */
    protected function safe_uploads_image($path){
        $uploads=wp_upload_dir();
        if(!is_string($path)||$path===''||empty($uploads['basedir'])||is_link($path))return false;
        $base=realpath($uploads['basedir']);
        $real=realpath($path);
        if(!$base||!$real||!is_file($real))return false;
        $base=trailingslashit(wp_normalize_path($base));
        $real=wp_normalize_path($real);
        return strpos($real,$base)===0 && in_array(strtolower(pathinfo($real,PATHINFO_EXTENSION)),['jpg','jpeg','png','webp','avif'],true);
    }
    protected function reoptimize_attachment($id){
        if($this->attachment_commit_held()) return $this->result('failed','Unresolved image recovery hold; no changes made.');
        $d = get_post_meta($id,self::META,true);
        $source = is_array($d) ? (string)($d['original_file']??'') : '';
        $oldmodern = (string)get_attached_file($id);
        // Legacy records may point to WordPress's intermediate WebP.
        // Never re-optimize from it or silently rewrite historical provenance.
        $original_mime=is_string($source)&&is_file($source)?wp_get_image_mime($source):false;
        if (!$this->verified_original_source($source,$original_mime) || !$this->safe_uploads_image($oldmodern)
            || (string)get_post_meta($id,'_dune_image_optimizer_original_file',true)!==$source)
            return $this->result('failed','Original provenance requires manual reconciliation; image preserved.');
        $oldmime = get_post_mime_type($id);
        $oldmetadata = wp_get_attachment_metadata($id);
        $before = max($this->source_baseline_bytes($source,$id),(int)($d['benefit_before']??0),(int)($d['before']??0));
        $targets = $this->target_mimes();
        if (!$targets) return $this->result('failed','Server supports neither AVIF nor WebP output.');
        if (!function_exists('wp_get_image_editor')) require_once ABSPATH.'wp-admin/includes/image.php';
        $saved = null; $used = ''; $errors=[];
        foreach ($targets as $target) {
            $editor=Dune_Image_Encoding::editor($source,$target);
            if (is_wp_error($editor)) {$errors[]=$editor->get_error_message();continue;}
            $sz=$editor->get_size();$max=(int)$this->settings()['max_dimension'];
            if(!empty($sz['width'])&&!empty($sz['height'])&&max($sz['width'],$sz['height'])>$max){
                $res=$editor->resize($max,$max,false);
                if(is_wp_error($res)){$errors[]=$res->get_error_message();continue;}
            }
            try {$random=bin2hex(random_bytes(8));}
            catch(Throwable $e){return $this->result('failed','Could not safely name an optimized image.');}
            $dest=preg_replace('/\.[^.]+$/','',$source).'-dune-reopt-'.$random.'.'.$this->ext_for_mime($target);
            // Unique staging output: never overwrite or remove the current live image.
            if(file_exists($dest)||is_link($dest))return $this->result('failed','Optimization destination already exists.');
            $saved=Dune_Image_Encoding::save($editor,$dest,$target);
            if(!is_wp_error($saved)&&!empty($saved['path'])&&$this->safe_uploads_image($saved['path'])){$used=$target;break;}
            if(is_file($dest)&&!is_link($dest))wp_delete_file($dest);
            $errors[]=is_wp_error($saved)?$saved->get_error_message():'Encoder produced unsafe or missing output.';
            $saved=null;
        }
        if(!$saved)return $this->result('failed','Re-optimization failed: '.implode(' | ',array_unique($errors)));
        $new=wp_normalize_path($saved['path']);$after=(int)filesize($new);
        if($after<=0||$after>=$before){wp_delete_file($new);return $this->result('skipped','Current settings would not produce a smaller image.');}
        $derivatives_before=$this->candidate_derivative_inventory($new);
        if(is_wp_error($derivatives_before)){ wp_delete_file($new);return $this->result('failed','Unable to establish safe derivative inventory.'); }
        $updated=update_attached_file($id,$new);
        $mime_result=$updated?wp_update_post(['ID'=>$id,'post_mime_type'=>$used],true):new WP_Error('dunehost_image_update','Could not update attachment.');
        if(!$updated||is_wp_error($mime_result)||get_attached_file($id)!==$new||get_post_mime_type($id)!==$used){
            $restored=$this->finish_failed_candidate($id,$oldmodern,$oldmime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Attachment update failed; previous image restored and candidate derivatives cleaned.':'Attachment update or derivative cleanup failed; recovery hold created.');
        }
        $this->processing=true;
        try{$metadata=wp_generate_attachment_metadata($id,$new);}
        catch(Throwable $e){$metadata=new WP_Error('dunehost_image_metadata','Metadata regeneration failed.');}
        finally{$this->processing=false;}
        if(is_wp_error($metadata)||!is_array($metadata)||!$metadata){
            $restored=$this->finish_failed_candidate($id,$oldmodern,$oldmime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Metadata regeneration failed; previous image restored and candidate derivatives cleaned.':'Metadata regeneration or derivative cleanup failed; recovery hold created.');
        }
        if(!$this->attachment_metadata_committed($id,$metadata)){
            $restored=$this->finish_failed_candidate($id,$oldmodern,$oldmime,$oldmetadata,$new,$derivatives_before);
            return $this->result('failed',$restored?'Metadata commit failed; previous image restored and candidate derivatives cleaned.':'Metadata commit or derivative cleanup failed; recovery hold created.');
        }
        // Prior optimized file and metadata derivatives remain intact for safe recovery.
        // Separate verified cleanup must handle any orphaned previous conversion.
        $savedbytes=max(0,$before-$after);
        $nd=['optimized_file'=>$new,'original_file'=>$source,'format'=>$used,'before'=>(int)filesize($source),'benefit_before'=>$before,'after'=>$after,'saved'=>$savedbytes,'conversion_saved'=>max(0,(int)filesize($source)-$after),'percent'=>$before?round(($savedbytes/$before)*100,1):0,'settings'=>['max_dimension'=>(int)$this->settings()['max_dimension'],'preferred_format'=>$this->settings()['preferred_format'],'avif_quality'=>(int)$this->settings()['avif_quality'],'webp_quality'=>(int)$this->settings()['webp_quality']],'time'=>time()];
        update_post_meta($id,self::META,$nd);
        return $this->result('optimized',sprintf('Re-optimized; image weight reduced by %s.',size_format($savedbytes,2)),$nd);
    }
    public function ajax_reopt_one(){check_ajax_referer('dunehost_image_bulk','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'Permission denied.'],403);$id=absint($_POST['attachment_id']??0);if(!$id)wp_send_json_error(['message'=>'Invalid attachment.'],400);wp_send_json_success(array_merge(['id'=>$id],$this->reoptimize_attachment($id)));}

    /** Export ZIPs cannot be written under web-accessible uploads or WP content. */
    protected function private_export_temp($prefix){
        // Prefer the previously accepted private allocator when an operator configured it.
        if(defined('DUNE_IMAGE_BACKUP_DIR')) return Dune_Image_Private_Storage::allocate(true);
        $root=realpath(sys_get_temp_dir());
        if(!$root || !is_dir($root) || !wp_is_writable($root))return new WP_Error('dunehost_image_tmp','Private temporary storage unavailable.');
        $root=rtrim(wp_normalize_path($root),'/');
        // Resolve the public roots through WordPress functions rather than raw
        // path constants: the site root via get_home_path(), and the content
        // directory derived from this plugin's own location (the plugins
        // directory sits directly inside the content directory).
        if(!function_exists('get_home_path'))require_once ABSPATH.'wp-admin/includes/file.php';
        $public=[get_home_path(),dirname(plugin_dir_path(__FILE__),2)];
        if(!empty($_SERVER['DOCUMENT_ROOT']))$public[]=sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT']));
        $uploads=wp_upload_dir();if(!empty($uploads['basedir']))$public[]=$uploads['basedir'];
        foreach($public as $path){
            $public_real=realpath($path);
            if(!$public_real)continue;
            $public_real=rtrim(wp_normalize_path($public_real),'/');
            if($root===$public_real||strpos($root,$public_real.'/')===0||strpos($public_real,$root.'/')===0)
                return new WP_Error('dunehost_image_tmp_public','Temporary export storage overlaps a public website directory.');
        }
        $name=@tempnam($root,$prefix);
        if(!$name||is_link($name)||!is_file($name)||!@chmod($name,0600) /* phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforcing owner-only 0600 on a private export temp file; WP_Filesystem cannot guarantee local permission bits. */){
            if($name&&is_file($name)&&!is_link($name))wp_delete_file($name);
            return new WP_Error('dunehost_image_tmp_create','Could not allocate an owner-only export file.');
        }
        // Guarantee the temporary export is deleted even when the caller exits
        // early (wp_die/exit on an error path); callers also delete explicitly.
        register_shutdown_function(static function()use($name){if(is_file($name))wp_delete_file($name);});
        return $name;
    }
    /** Large or unreadable database fields mean cleanup cannot prove non-use. */
    /** Confirm reference inspection can be completed without an unbounded SELECT. */
    protected function destructive_db_references_complete(){
        return is_string($this->reference_haystack());
    }
    /**
     * Read all standard core reference columns in bounded cursor batches.
     * A failed query, non-string field or exceeded byte budget denies deletion.
     * This DOES NOT inspect arbitrary third-party custom tables; consequently it
     * is not sufficient alone to authorize irreversible cleanup on unknown sites.
     */
    protected function reference_haystack(){
        global $wpdb;
        $sources=[
            [$wpdb->posts,'ID','post_content','posts'],
            [$wpdb->postmeta,'meta_id','meta_value','postmeta'],
            [$wpdb->options,'option_id','option_value','options'],
        ];
        $pieces=[];$total=0;$rows_seen=0;
        foreach($sources as $spec){
            list($table,$id,$field,$source_key)=$spec;
            // All identifiers originate from the WordPress wpdb object or literals,
            // not from user input. Values remain bound through prepare().
            if(!preg_match('/^[A-Za-z0-9_]+$/D',(string)$table))return new WP_Error('dunehost_image_reference_table','Invalid reference table.');
            $cursor=0;
            do{
                // Identifiers are bound with %i; each WHERE clause below is a
                // fixed literal chosen by $source_key, never user input.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cursor scan of core reference columns; caching would defeat the safety check.
                if('posts'===$source_key){
                    $rows=$wpdb->get_results($wpdb->prepare("SELECT %i AS dune_id, SUBSTRING(%i, 1, 2097153) AS dune_value FROM %i WHERE %i > %d AND post_status NOT IN ('trash','auto-draft') AND post_content <> '' ORDER BY %i ASC LIMIT 8",$id,$field,$table,$id,$cursor,$id),ARRAY_A);
                }elseif('postmeta'===$source_key){
                    $rows=$wpdb->get_results($wpdb->prepare("SELECT %i AS dune_id, SUBSTRING(%i, 1, 2097153) AS dune_value FROM %i WHERE %i > %d AND meta_value <> '' AND meta_key NOT LIKE %s ORDER BY %i ASC LIMIT 8",$id,$field,$table,$id,$cursor,$wpdb->esc_like('_dune_image_optimizer').'%',$id),ARRAY_A);
                }else{
                    $rows=$wpdb->get_results($wpdb->prepare("SELECT %i AS dune_id, SUBSTRING(%i, 1, 2097153) AS dune_value FROM %i WHERE %i > %d AND option_value <> '' ORDER BY %i ASC LIMIT 8",$id,$field,$table,$id,$cursor,$id),ARRAY_A);
                }
                // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                if(!is_array($rows)||!empty($wpdb->last_error))return new WP_Error('dunehost_image_reference_db','Database reference query failed.');
                foreach($rows as $row){
                    if(!isset($row['dune_id'])||!array_key_exists('dune_value',$row)||!is_string($row['dune_value'])||(int)$row['dune_id']<=$cursor)
                        return new WP_Error('dunehost_image_reference_row','Database reference data could not be validated.');
                    $cursor=(int)$row['dune_id'];$value=$row['dune_value'];
                    if(strlen($value)>2*1024*1024)return new WP_Error('dunehost_image_reference_large','A reference field exceeds the safe verification limit.');
                    $total+=strlen($value);$rows_seen++;
                    if($total>64*1024*1024||$rows_seen>500000)return new WP_Error('dunehost_image_reference_budget','Site reference data exceeds the bounded verification budget.');
                    $pieces[]=$value;
                }
            }while(count($rows)===8);
        }
        return implode("\n",$pieces);
    }
    protected function uploads_context(){
        $u=wp_upload_dir();
        if(empty($u['basedir'])||empty($u['baseurl'])) return new WP_Error('dunehost_image_uploads','Uploads directory is unavailable.');
        return ['basedir'=>wp_normalize_path($u['basedir']),'baseurl'=>untrailingslashit($u['baseurl'])];
    }

    protected function editor_name(){if(class_exists('Imagick'))return'ImageMagick';if(extension_loaded('gd'))return'GD';return'Unknown / unavailable';}

    protected function original_inventory($verify_references=false){
        global $wpdb;
        $ctx=$this->uploads_context();
        $base=is_wp_error($ctx)?'':$ctx['basedir'];
        $baseurl=is_wp_error($ctx)?'':$ctx['baseurl'];
        $records=[];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing attachments by plugin meta key; no core API covers this and results must be current.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing attachments by plugin meta key; no core API covers this and results must be current.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s",self::META),ARRAY_A);
        foreach((array)$rows as $row){
            $d=maybe_unserialize($row['meta_value']); if(!is_array($d)||empty($d['original_file']))continue;
            $orig=wp_normalize_path($d['original_file']);$modern=!empty($d['optimized_file'])?wp_normalize_path($d['optimized_file']):wp_normalize_path((string)get_attached_file((int)$row['post_id']));
            $records[$orig]=['source'=>'Media Library','attachment_id'=>(int)$row['post_id'],'original'=>$orig,'modern'=>$modern,'saved'=>(int)($d['saved']??0),'before'=>(int)($d['before']??0),'after'=>(int)($d['after']??0)];
        }
        foreach(['dune_image_optimizer_live_migrations'=>'DB migration','dune_image_optimizer_theme_migrations'=>'Theme migration'] as $opt=>$label){
            $manifest=get_option($opt,[]);if(!is_array($manifest)||!$base)continue;
            foreach($manifest as $d){if(empty($d['old_rel'])||empty($d['new_rel']))continue;$orig=wp_normalize_path(trailingslashit($base).ltrim($d['old_rel'],'/'));$modern=wp_normalize_path(trailingslashit($base).ltrim($d['new_rel'],'/'));
                if(!isset($records[$orig]))$records[$orig]=['source'=>$label,'attachment_id'=>0,'original'=>$orig,'modern'=>$modern,'saved'=>(int)($d['saved']??0),'before'=>(int)($d['before']??0),'after'=>(int)($d['after']??0)];
            }
        }

        $haystack='';$fs_hits=[];
        if($verify_references){
            $haystack=$this->reference_haystack();

        }
        $current_files=[];
        foreach((array)get_posts(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>-1]) as $id){$f=get_attached_file($id);if($f)$current_files[wp_normalize_path($f)]=true;}

        $out=[];
        $real_base=$base?realpath($base):false;
        $real_base=$real_base?trailingslashit(wp_normalize_path($real_base)):'';
        foreach($records as $r){
            $orig=$r['original'];$modern=$r['modern'];$exists=is_file($orig);$modern_ok=$modern&&is_file($modern)&&$modern!==$orig;$extension=strtolower(pathinfo($orig,PATHINFO_EXTENSION));
            $expected_mime=$extension==='png'?'image/png':(in_array($extension,['jpg','jpeg'],true)?'image/jpeg':'');
            $legacy=$expected_mime!==''&&$exists&&wp_get_image_mime($orig)===$expected_mime;
            // Metadata and migration manifests must NEVER authorize operations outside uploads.
            // Resolve paths to defeat ../ traversal and symlinks, including symlinked parents.
            $real_orig=$exists?realpath($orig):false;
            $real_modern=$modern_ok?realpath($modern):false;
            $safe_original=$real_base&&$real_orig&&!is_link($orig)&&strpos(wp_normalize_path($real_orig),$real_base)===0;
            $safe_modern=$real_base&&$real_modern&&!is_link($modern)&&strpos(wp_normalize_path($real_modern),$real_base)===0;
            $rel=($safe_original&&$base&&strpos($orig,trailingslashit($base))===0)?ltrim(str_replace($base,'',$orig),'/'):'';
            $db_ref=false;$fs_ref=false;
            if($verify_references&&$rel&&!is_wp_error($haystack)){$db_ref=(false!==strpos($haystack,$rel))||(false!==strpos($haystack,rawurlencode($rel)))||($baseurl&&false!==strpos($haystack,$baseurl.'/'.$rel));$fs_ref=$this->original_has_file_reference($rel);}
            $current_elsewhere=!empty($current_files[$orig]);
            $r['exists']=$exists;$r['bytes']=$exists?(int)filesize($orig):0;$r['modern_ok']=$modern_ok;$r['rel']=$rel;$r['safe_path']=(bool)$safe_original;$r['db_ref']=$db_ref;$r['fs_ref']=$fs_ref;$r['verified']=$safe_original&&$safe_modern&&$rel!==''&&$legacy&&!$current_elsewhere&&(!$verify_references||(!is_wp_error($haystack)&&!$db_ref&&!$fs_ref));
            $out[]=$r;
        }
        return $out;
    }

    /**
     * Fail-closed check for preserved originals; this is not a full site usage audit.
     * A positive or indeterminate result prevents deletion. Never follow symlinked files.
     */
    protected function original_has_file_reference($relative_path){
        $relative_path=ltrim((string)$relative_path,'/');
        if(''===$relative_path)return true;
        $roots=[];
        foreach([get_stylesheet_directory(),get_template_directory()] as $path){
            if(is_string($path)&&is_dir($path))$roots[]=wp_normalize_path($path);
        }
        $uploads=wp_upload_dir();
        if(!empty($uploads['basedir'])){
            foreach(['elementor/css','css'] as $relative){
                $path=wp_normalize_path(trailingslashit($uploads['basedir']).$relative);
                if(is_dir($path))$roots[]=$path;
            }
        }
        $needle=basename($relative_path);
        $extensions=['css'=>true,'php'=>true,'html'=>true,'htm'=>true,'js'=>true,'json'=>true,'txt'=>true,'xml'=>true];
        $inspected=0;
        foreach(array_unique($roots) as $root){
            try{
                $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
                foreach($files as $file){
                    if($file->isLink()||!$file->isFile())continue;
                    if(!isset($extensions[strtolower($file->getExtension())]))continue;
                    if(++$inspected>10000)return true;
                    $bytes=$file->getSize();
                    if($bytes>5*1024*1024)return true;
                    $contents=@file_get_contents($file->getPathname());
                    if(false===$contents)return true;
                    if(false!==strpos($contents,$relative_path)||false!==strpos($contents,$needle))return true;
                }
            }catch(Exception $error){return true;}
        }
        return false;
    }

    protected function image_report(){
        $inv=$this->original_inventory(false);$count=0;$orig_count=0;$orig_bytes=0;$saved=0;
        foreach($inv as $r){$count++;$saved+=(int)$r['saved'];if($r['exists']){$orig_count++;$orig_bytes+=(int)$r['bytes'];}}
        $reclaimed=(int)get_option('dune_image_optimizer_reclaimed_total',0);if(!$reclaimed){$last=get_option('dune_image_optimizer_last_cleanup',[]);$reclaimed=(int)($last['bytes']??0);}
        return ['optimized'=>$count,'originals'=>$orig_count,'original_bytes'=>$orig_bytes,'saved'=>$saved,'reclaimed'=>$reclaimed];
    }
    protected function originals_notice(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only redirect notices; values are absint()-cast and escaped, no state changes.
        if(isset($_GET['dunehost_image_deleted'])){echo '<div class="notice notice-success is-dismissible"><p><strong>DuneHost Image:</strong> '.esc_html(absint($_GET['dunehost_image_deleted'])).' verified original(s) removed. '.esc_html(size_format(absint($_GET['dunehost_image_bytes']??0),2)).' reclaimed.</p></div>';}
        if(isset($_GET['dunehost_image_skipped'])&&absint($_GET['dunehost_image_skipped'])){echo '<div class="notice notice-warning is-dismissible"><p><strong>DuneHost Image:</strong> '.esc_html(absint($_GET['dunehost_image_skipped'])).' original(s) were kept because Dune could not prove they were safe to remove.</p></div>';}
    }
    /**
     * References that exist only inside theme or plugin files are never
     * modified by this plugin; the reference journal records them in the
     * dune_image_optimizer_manual_reference_updates option instead, and they
     * are listed here so an administrator can update them manually.
     */
    public function manual_reference_notice(){
        $notices=get_option('dune_image_optimizer_manual_reference_updates',[]);
        if(!is_array($notices)||!$notices)return;
        echo '<div class="notice notice-warning"><p><strong>DuneHost Image:</strong> '.esc_html__( 'The image references below were found only inside theme or plugin files. This plugin does not modify those files, so please update them manually:', 'dunehost-image' ).'</p><ul style="list-style:disc;margin-left:20px">';
        foreach(array_slice($notices,0,20) as $n){
            if(!is_array($n))continue;
            echo '<li><code>'.esc_html((string)($n['file']??'')).'</code> &mdash; '.esc_html((string)($n['old_rel']??'')).' &rarr; '.esc_html((string)($n['new_rel']??'')).'</li>';
        }
        echo '</ul><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="dunehost_image_clear_reference_notices">';
        wp_nonce_field('dunehost_image_clear_reference_notices');
        echo '<p><button class="button">'.esc_html__( 'Mark as reviewed', 'dunehost-image' ).'</button></p></form></div>';
    }
    public function clear_reference_notices(){
        if(!current_user_can('manage_options'))wp_die('Permission denied.');
        check_admin_referer('dunehost_image_clear_reference_notices');
        delete_option('dune_image_optimizer_manual_reference_updates');
        wp_safe_redirect(add_query_arg(['page'=>'dunehost-image'],admin_url('admin.php')));
        exit;
    }
    public function download_originals(){
        if(!current_user_can('manage_options'))wp_die('Permission denied.');check_admin_referer('dunehost_image_download_originals');
        $inv=$this->original_inventory(false);$files=[];foreach($inv as $r)if($r['exists']&&!empty($r['safe_path']))$files[$r['original']]=$r;
        if(!$files)wp_die('No preserved originals are currently available to download.');
        $zipfile=$this->private_export_temp('dune-orig-');if(is_wp_error($zipfile))wp_die(esc_html($zipfile->get_error_message()));
        if(class_exists('ZipArchive')){$zip=new ZipArchive();if(true!==$zip->open($zipfile,ZipArchive::CREATE|ZipArchive::OVERWRITE))wp_die('Could not create the ZIP archive.');foreach($files as $path=>$r){$name=$r['rel']?'uploads/'.$r['rel']:'originals/'.basename($path);$zip->addFile($path,$name);} $manifest=['created_utc'=>gmdate('c'),'plugin_version'=>self::VERSION,'original_count'=>count($files),'original_bytes'=>array_sum(array_map(function($r){return(int)$r['bytes'];},$files))];$zip->addFromString('dune-image-manifest.json',wp_json_encode($manifest,JSON_PRETTY_PRINT));$zip->close();}
        else{require_once ABSPATH.'wp-admin/includes/class-pclzip.php';$archive=new PclZip($zipfile);$list=[];foreach(array_keys($files) as $f)$list[]=$f;if(!$archive->create($list,PCLZIP_OPT_REMOVE_ALL_PATH))wp_die('Could not create ZIP archive on this server.');}
        nocache_headers();header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="dune-image-originals-'.gmdate('Y-m-d-His').'.zip"');header('Content-Length: '.filesize($zipfile));
        readfile($zipfile); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a private ZIP download; WP_Filesystem would load the whole archive into memory.
        wp_delete_file($zipfile);
        exit;
    }
    public function delete_originals(){
        if(!current_user_can('manage_options'))wp_die('Permission denied.');check_admin_referer('dunehost_image_delete_originals');if(empty($_POST['dunehost_image_confirm_delete']))wp_die('Deletion confirmation was not checked.');
        // Protect sites with unknown custom tables, page-builder storage and late writes.
        // Enable only for explicit disposable staging acceptance; no automatic deletion.
        if(!class_exists('Dune_Image_Reference_Journal') || Dune_Image_Reference_Journal::unresolved() || get_option('dune_image_optimizer_reference_commit_hold',false))wp_die('An unresolved or uncommitted reference migration blocks original deletion.');
        if(!defined('DUNE_IMAGE_ALLOW_ORIGINAL_DELETION') || DUNE_IMAGE_ALLOW_ORIGINAL_DELETION !== true)wp_die('Original deletion is disabled pending complete staging reference-safety acceptance. Preserved originals remain available.');
        if(!$this->destructive_db_references_complete())wp_die('Database reference evidence is incomplete. No original images were deleted.');
        $inv=$this->original_inventory(true);$deleted=0;$bytes=0;$skipped=0;
        foreach($inv as $r){if(!$r['exists'])continue;if(!$r['verified']){$skipped++;continue;}$sz=(int)$r['bytes'];if(wp_delete_file($r['original'])){$deleted++;$bytes+=$sz;}else{$skipped++;}}
        if($bytes>0)update_option('dune_image_optimizer_reclaimed_total',(int)get_option('dune_image_optimizer_reclaimed_total',0)+$bytes,false);$url=add_query_arg(['page'=>'dunehost-image','dunehost_image_deleted'=>$deleted,'dunehost_image_bytes'=>$bytes,'dunehost_image_skipped'=>$skipped],admin_url('admin.php'));wp_safe_redirect($url);exit;
    }
    public function inject_dune_dashboard_report(){
        if(!current_user_can('manage_options'))return;
        $r=$this->image_report();
        $active=!empty($this->settings()['auto_upload']);
        $state=$active?__( 'Active', 'dunehost-image' ):__( 'Needs attention', 'dunehost-image' );
        $state_color=$active?'#16803a':'#996800';
        $note=$active?__( 'New images are optimized automatically when you upload them.', 'dunehost-image' ):__( 'Automatic optimization is off. New uploads will not be optimized.', 'dunehost-image' );
        $url=add_query_arg(['page'=>'dunehost-image'],admin_url('admin.php'));
        // Shared Overview card anatomy (identical in Image/SEO/Cache):
        // header (title+lead | status) -> 3 metric tiles -> footer (note | View <Plugin>).
        $tile='background:#f6f7f7;border-radius:10px;padding:16px';
        $value='font-size:24px;font-weight:600;line-height:1.2;display:block';
        $label='color:#50575e;font-size:13px';
        $html='<div id="dune-image-dashboard-report" style="box-sizing:border-box;background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:20px 22px;margin:18px 0">'
        .'<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap"><div><h2 style="margin:0">'.esc_html__( 'Images', 'dunehost-image' ).'</h2><p style="color:#50575e;margin:7px 0 0">'.esc_html__( 'Automatic image optimization for faster page loads.', 'dunehost-image' ).'</p></div><strong style="color:'.$state_color.'">● '.esc_html($state).'</strong></div>'
        .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:18px">'
        .'<div style="'.$tile.'"><strong style="'.$value.'">'.esc_html(number_format_i18n($r['optimized'])).'</strong><span style="'.$label.'">'.esc_html__( 'Images optimized', 'dunehost-image' ).'</span></div>'
        .'<div style="'.$tile.'"><strong style="'.$value.'">'.esc_html($r['saved'] > 0 ? size_format($r['saved'],2) : '0 MB').'</strong><span style="'.$label.'">'.esc_html__( 'Image weight reduced', 'dunehost-image' ).'</span></div>'
        .'<div style="'.$tile.'"><strong style="'.$value.'">'.esc_html($r['reclaimed'] > 0 ? size_format($r['reclaimed'],2) : '0 MB').'</strong><span style="'.$label.'">'.esc_html__( 'Storage reclaimed from cleanup', 'dunehost-image' ).'</span></div>'
        .'</div>'
        .'<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:18px"><span style="color:#50575e">'.esc_html($note).'</span><a class="button" href="'.esc_url($url).'">'.esc_html__( 'View Images', 'dunehost-image' ).'</a></div>'
        .'</div>';
        wp_enqueue_script('dunehost-image-dashboard',plugins_url('assets/dashboard.js',__FILE__),[],self::VERSION,true);
        wp_localize_script('dunehost-image-dashboard','duneHostImageDashboard',['html'=>$html]);
    }
    /** Enqueue admin CSS/JS only on this plugin's screens. */
    public function enqueue_admin_assets($hook){
        if('toplevel_page_dune'===$hook||'toplevel_page_dunehost'===$hook){ wp_enqueue_style('dunehost-image-admin',plugins_url('assets/admin.css',__FILE__),[],self::VERSION); $this->inject_dune_dashboard_report(); return; }
        // Hook suffix is {parent}_page_dunehost-image; the parent segment
        // depends on which DuneHost plugin registered the top-level menu.
        if('_page_dunehost-image'!==substr((string)$hook,-20)) return;
        wp_enqueue_style('dunehost-image-admin',plugins_url('assets/admin.css',__FILE__),[],self::VERSION);
        wp_enqueue_script('dunehost-image-admin',plugins_url('assets/admin.js',__FILE__),[],self::VERSION,true);
        wp_localize_script('dunehost-image-admin','duneHostImage',[
            'ajaxUrl'=>admin_url('admin-ajax.php'),
            'nonce'=>wp_create_nonce('dunehost_image_bulk'),
            'i18n'=>[
                'Hide Advanced Tools'=>__('Hide Advanced Tools','dunehost-image'),
                'Advanced Tools'=>__('Advanced Tools','dunehost-image'),
                'Scanning…'=>__('Scanning…','dunehost-image'),
                'Scan failed'=>__('Scan failed','dunehost-image'),
                '✓ All Media Library images are optimized.'=>__('✓ All Media Library images are optimized.','dunehost-image'),
                'Scan Images'=>__('Scan Images','dunehost-image'),
                'Checking…'=>__('Checking…','dunehost-image'),
                'Check failed'=>__('Check failed','dunehost-image'),
                '✓ Existing optimized images already match the current settings.'=>__('✓ Existing optimized images already match the current settings.','dunehost-image'),
                'Check Images'=>__('Check Images','dunehost-image'),
                'Re-optimizing '=>__('Re-optimizing ','dunehost-image'),
                'Re-optimization complete: '=>__('Re-optimization complete: ','dunehost-image'),
                'Optimizing images '=>__('Optimizing images ','dunehost-image'),
                'Optimization complete: '=>__('Optimization complete: ','dunehost-image'),
            ],
        ]);
    }

    public function overview_page(){if(!current_user_can('manage_options'))return;?>
<div class="wrap dio-wrap"><div class="dio-brand-head"><img class="dio-brand-logo" src="<?php echo esc_url(plugins_url('assets/dunehost-logo.png',__FILE__)); ?>" alt="DuneHost"><div class="dio-brand-text"><h1><?php esc_html_e( 'DuneHost', 'dunehost-image' ); ?></h1><p class="dio-lead"><?php esc_html_e( 'Simple WordPress tools by dune.host.', 'dunehost-image' ); ?></p></div></div><hr class="wp-header-end"></div>
<?php }
    public function settings_page(){if(!current_user_can('manage_options'))return;$s=$this->settings();$avif=$this->supports_mime('image/avif');$webp=$this->supports_mime('image/webp');$report=$this->image_report();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only redirect notice; values are absint()-cast and escaped, no state changes.
        $cleanup_notice=isset($_GET['dio_cleanup_removed'])?['removed'=>absint($_GET['dio_cleanup_removed']),'families'=>absint($_GET['dio_cleanup_families']??0),'bytes'=>absint($_GET['dio_cleanup_bytes']??0),'kept'=>absint($_GET['dio_cleanup_kept']??0)]:null;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        ?>
<div class="wrap dio-wrap"><div class="dio-brand-head"><img class="dio-brand-logo" src="<?php echo esc_url(plugins_url('assets/dunehost-logo.png',__FILE__)); ?>" alt="DuneHost"><div class="dio-brand-text"><h1><?php esc_html_e( 'DuneHost Image', 'dunehost-image' ); ?> <span class="dio-version">v<?php echo esc_html(self::VERSION); ?></span></h1><p class="dio-lead"><?php esc_html_e( 'Automatic image optimization for a faster WordPress site.', 'dunehost-image' ); ?></p></div></div><hr class="wp-header-end"><?php if(null!==$cleanup_notice):$cr=$cleanup_notice['removed'];$cf=$cleanup_notice['families'];$cb=$cleanup_notice['bytes'];$ck=$cleanup_notice['kept'];?><div class="notice notice-success is-dismissible"><p><strong><?php esc_html_e( 'DuneHost Image:', 'dunehost-image' ); ?></strong> <?php esc_html_e( 'removed', 'dunehost-image' ); ?> <?php echo esc_html(number_format_i18n($cr));?> verified-unused file(s) from <?php echo esc_html(number_format_i18n($cf));?> image families, reclaiming <?php echo esc_html(size_format($cb,2));?>. <?php echo esc_html(number_format_i18n($ck));?> family candidate(s) were kept by the final safety check.</p></div><?php endif;?>
<?php $this->originals_notice();?>
<?php $this->manual_reference_notice();?>
<section class="dio-status-card <?php echo !empty($s['auto_upload'])?'is-active':'is-paused';?>"><div class="dio-status-icon"><?php echo !empty($s['auto_upload'])?'✓':'!';?></div><div><h2><?php echo !empty($s['auto_upload'])?esc_html__( 'Image optimization is active', 'dunehost-image' ):esc_html__( 'Automatic optimization is off', 'dunehost-image' );?></h2><p><?php echo !empty($s['auto_upload'])?esc_html__( 'New images are optimized automatically when you upload them.', 'dunehost-image' ):esc_html__( 'New uploads will not be optimized until automatic optimization is enabled.', 'dunehost-image' );?></p></div></section>
<section class="dio-card"><h2><?php esc_html_e( 'Image Report', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'What DuneHost Image has saved on this site so far.', 'dunehost-image' ); ?></p><div class="dio-metrics dio-metrics-simple"><div><strong><?php echo esc_html(number_format_i18n($report['optimized']));?></strong><span><?php esc_html_e( 'Images optimized', 'dunehost-image' ); ?></span></div><div><strong><?php echo esc_html($report['saved'] > 0 ? size_format($report['saved'],2) : '0 MB');?></strong><span><?php esc_html_e( 'Image weight reduced', 'dunehost-image' ); ?></span></div><div><strong><?php echo esc_html($report['reclaimed'] > 0 ? size_format($report['reclaimed'],2) : '0 MB');?></strong><span><?php esc_html_e( 'Storage reclaimed from cleanup', 'dunehost-image' ); ?></span></div></div></section>
<div class="dio-grid dio-grid-customer"><section class="dio-card"><h2><?php esc_html_e( 'Automatic Optimization', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'Dune can optimize new JPEG and PNG images automatically when they are uploaded.', 'dunehost-image' ); ?></p><form method="post" action="options.php"><?php settings_fields('dune_image_optimizer_group');?><input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY);?>[max_dimension]" value="<?php echo esc_attr($s['max_dimension']);?>"><input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY);?>[preferred_format]" value="<?php echo esc_attr($s['preferred_format']);?>"><input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY);?>[avif_quality]" value="<?php echo esc_attr($s['avif_quality']);?>"><input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY);?>[webp_quality]" value="<?php echo esc_attr($s['webp_quality']);?>"><label class="dio-switch-row"><span><strong><?php esc_html_e( 'Optimize new images automatically', 'dunehost-image' ); ?></strong><small><?php esc_html_e( 'Recommended for most websites.', 'dunehost-image' ); ?></small></span><span class="dio-toggle"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY);?>[auto_upload]" value="1" <?php checked(!empty($s['auto_upload']));?> onchange="this.form.submit()"><span class="dio-toggle-ui" aria-hidden="true"></span></span></label></form></section>
<section class="dio-card"><h2><?php esc_html_e( 'Existing Images', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'Find images already in your Media Library and safely optimize them.', 'dunehost-image' ); ?></p><p><button class="button" id="dio-scan"><?php esc_html_e( 'Scan Images', 'dunehost-image' ); ?></button> <button class="button button-primary" id="dio-start" disabled><?php esc_html_e( 'Optimize Images', 'dunehost-image' ); ?></button></p><div id="dio-summary" class="dio-summary" hidden></div><?php if($report['optimized']):?><div class="dio-reopt"><h3><?php esc_html_e( 'Re-optimize existing images', 'dunehost-image' ); ?></h3><p class="description"><?php esc_html_e( 'Changed image quality or format? Dune can re-create previously optimized images from their preserved source. Nothing runs automatically.', 'dunehost-image' ); ?></p><p><button class="button" id="dio-reopt-scan"><?php esc_html_e( 'Check Images', 'dunehost-image' ); ?></button> <button class="button button-primary" id="dio-reopt-start" disabled><?php esc_html_e( 'Re-optimize Images', 'dunehost-image' ); ?></button></p><div id="dio-reopt-summary" class="dio-summary" hidden></div><div id="dio-reopt-progress" hidden><div class="dio-progress"><span id="dio-reopt-bar"></span></div><p id="dio-reopt-text"></p></div></div><?php endif;?><div id="dio-progress-wrap" hidden><div class="dio-progress"><span id="dio-progress-bar"></span></div><p id="dio-progress-text"></p><div id="dio-results" class="dio-results"></div><details id="dio-log-wrap" hidden><summary><?php esc_html_e( 'Detailed log', 'dunehost-image' ); ?></summary><pre id="dio-log"></pre></details></div></section></div>
<div class="dio-advanced-entry"><button type="button" class="button-link dio-advanced-toggle" id="dio-advanced-toggle"><?php esc_html_e( 'Advanced Tools', 'dunehost-image' ); ?></button><span><?php esc_html_e( 'Maintenance, diagnostics and expert controls.', 'dunehost-image' ); ?></span></div>
<div class="dio-advanced-intro dio-advanced-only"><strong><?php esc_html_e( 'Advanced Tools', 'dunehost-image' ); ?></strong><p><?php esc_html_e( 'These controls are intended for site maintenance and troubleshooting. Most websites do not need them during normal operation.', 'dunehost-image' ); ?></p></div>
<section class="dio-card dio-advanced-only"><h2><?php esc_html_e( 'Image Settings', 'dunehost-image' ); ?></h2><p class="description"><?php esc_html_e( 'These settings control how Dune creates optimized image files. The defaults are suitable for most sites.', 'dunehost-image' ); ?></p><form method="post" action="options.php"><?php settings_fields('dune_image_optimizer_group');?><table class="form-table"><tr><th><label for="dio-max"><?php esc_html_e( 'Maximum image dimension', 'dunehost-image' ); ?></label></th><td><input id="dio-max" type="number" min="800" max="4096" step="10" name="<?php echo esc_attr(self::OPTION_KEY);?>[max_dimension]" value="<?php echo esc_attr($s['max_dimension']);?>"> px<p class="description"><?php esc_html_e( 'Images larger than this are resized. Smaller images are still compressed and converted.', 'dunehost-image' ); ?></p></td></tr><tr><th><label for="dio-format"><?php esc_html_e( 'Preferred modern format', 'dunehost-image' ); ?></label></th><td><select id="dio-format" name="<?php echo esc_attr(self::OPTION_KEY);?>[preferred_format]"><option value="avif" <?php selected($s['preferred_format'],'avif');?>><?php esc_html_e( 'AVIF → WebP fallback', 'dunehost-image' ); ?></option><option value="webp" <?php selected($s['preferred_format'],'webp');?>><?php esc_html_e( 'WebP → AVIF fallback', 'dunehost-image' ); ?></option></select></td></tr><tr><th><label for="dio-quality-preset"><?php esc_html_e( 'Image quality', 'dunehost-image' ); ?></label></th><td><select id="dio-quality-preset"><option value="balanced"><?php esc_html_e( 'Balanced — recommended', 'dunehost-image' ); ?></option><option value="high"><?php esc_html_e( 'High quality', 'dunehost-image' ); ?></option><option value="smaller"><?php esc_html_e( 'Smaller files', 'dunehost-image' ); ?></option><option value="custom"><?php esc_html_e( 'Custom', 'dunehost-image' ); ?></option></select><p class="description"><?php esc_html_e( 'Choose the balance between visual quality and file size. Balanced is recommended for most websites.', 'dunehost-image' ); ?></p><div id="dio-custom-quality" style="margin-top:12px"><label>AVIF <input id="dio-avif-quality" type="number" min="35" max="95" name="<?php echo esc_attr(self::OPTION_KEY);?>[avif_quality]" value="<?php echo esc_attr($s['avif_quality']);?>" style="width:80px"></label>&nbsp;&nbsp;<label>WebP <input id="dio-webp-quality" type="number" min="40" max="100" name="<?php echo esc_attr(self::OPTION_KEY);?>[webp_quality]" value="<?php echo esc_attr($s['webp_quality']);?>" style="width:80px"></label><p class="description"><?php esc_html_e( 'Custom values are for advanced tuning.', 'dunehost-image' ); ?></p></div></td></tr></table><input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY);?>[auto_upload]" value="<?php echo !empty($s['auto_upload']) ? '1' : '0';?>"><?php submit_button(__( 'Save Settings', 'dunehost-image' ));?></form></section>
<section class="dio-card dio-advanced-only"><h2><?php esc_html_e( 'System Compatibility', 'dunehost-image' ); ?></h2><dl class="dio-status-list"><div><dt><?php esc_html_e( 'Image engine', 'dunehost-image' ); ?></dt><dd><?php echo esc_html($this->editor_name());?></dd></div><div><dt>AVIF</dt><dd class="<?php echo $avif?'dio-ok':'dio-bad';?>"><?php echo $avif?esc_html__( '✓ Supported', 'dunehost-image' ):esc_html__( '✕ Not supported', 'dunehost-image' );?></dd></div><div><dt>WebP</dt><dd class="<?php echo $webp?'dio-ok':'dio-bad';?>"><?php echo $webp?esc_html__( '✓ Supported', 'dunehost-image' ):esc_html__( '✕ Not supported', 'dunehost-image' );?></dd></div><div><dt><?php esc_html_e( 'Automatic optimization', 'dunehost-image' ); ?></dt><dd class="<?php echo !empty($s['auto_upload'])?'dio-ok':'';?>"><?php echo !empty($s['auto_upload'])?esc_html__( '✓ Active', 'dunehost-image' ):esc_html__( 'Disabled', 'dunehost-image' );?></dd></div></dl></section>
<?php do_action('dune_image_pro_settings_panel'); ?>
<?php if (class_exists('Dune_Image_Pro_Runtime')): ?>
<section class="dio-card dio-advanced-only dio-pro-active"><h2><?php esc_html_e( 'DuneHost Image Pro — Active', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'Advanced auditing and reporting tools are available above. Free optimization remains unlimited.', 'dunehost-image' ); ?></p><?php do_action('dune_image_pro_license_status'); ?></section>
<?php else: ?>
<section class="dio-card dio-advanced-only"><h2><?php esc_html_e( 'Additional tools with DuneHost Image Pro', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'DuneHost Image Pro is a separately installed extension for full uploads auditing, usage analysis and verified cleanup. Unlimited automatic and Media Library optimization remains free.', 'dunehost-image' ); ?></p></section>
<?php endif; ?>

<?php $original_delete_enabled = defined('DUNE_IMAGE_ALLOW_ORIGINAL_DELETION') && DUNE_IMAGE_ALLOW_ORIGINAL_DELETION === true; ?>
<section class="dio-card dio-originals dio-advanced-only"><h2><?php esc_html_e( 'Original Image Management', 'dunehost-image' ); ?></h2><p><?php esc_html_e( 'Dune is currently retaining', 'dunehost-image' ); ?> <strong><?php echo esc_html(number_format_i18n($report['originals']));?></strong> <?php esc_html_e( 'original files using', 'dunehost-image' ); ?> <strong><?php echo esc_html(size_format($report['original_bytes'],2));?></strong><?php esc_html_e( '. Download a backup before removing anything.', 'dunehost-image' ); ?></p><div class="dio-original-actions"><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="dunehost_image_download_originals"><?php wp_nonce_field('dunehost_image_download_originals');?><button class="button button-secondary" <?php disabled(!$report['originals']);?>><?php esc_html_e( 'Download All Originals (.zip)', 'dunehost-image' ); ?></button></form><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Dune will delete only originals it can verify have a modern replacement and no remaining WordPress/theme/CSS reference. Continue?', 'dunehost-image' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ); ?>);"><input type="hidden" name="action" value="dunehost_image_delete_originals"><?php wp_nonce_field('dunehost_image_delete_originals');?><label class="dio-danger-check"><input type="checkbox" name="dunehost_image_confirm_delete" value="1" <?php disabled(!$original_delete_enabled); ?> <?php echo $original_delete_enabled ? 'required' : ''; ?>> <?php esc_html_e( 'I have tested the site and understand this permanently removes verified originals.', 'dunehost-image' ); ?></label><button class="button dio-delete-button" <?php disabled(!$report['originals'] || !$original_delete_enabled); ?>><?php esc_html_e( 'Remove Verified Originals', 'dunehost-image' ); ?></button></form></div><?php if (!$original_delete_enabled): ?><p class="dio-safety-disabled" role="status"><?php esc_html_e( 'Original deletion is unavailable until reference-safety acceptance and explicit site-owner authorization. Your originals are preserved.', 'dunehost-image' ); ?></p><?php endif; ?><p class="description"><strong><?php esc_html_e( 'Safety check:', 'dunehost-image' ); ?></strong> <?php esc_html_e( 'before deletion Dune re-scans WordPress database references and theme/CSS/generated files. Any original still referenced, missing a verified modern replacement, or otherwise uncertain is kept.', 'dunehost-image' ); ?></p></section>
<?php do_action('dune_image_pro_footer_panel'); ?></div><?php }
}
Dune_Image_Optimizer::instance();

