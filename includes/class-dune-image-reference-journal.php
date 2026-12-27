<?php
if (!defined('ABSPATH')) exit;

/**
 * WordPress.org build variant of Dune_Image_Reference_Journal.
 *
 * This file replaces includes/class-dune-image-reference-journal.php in the
 * WordPress.org package only (see build_image_org.py). The hosted build keeps
 * the full journal, which can also rewrite references inside active-theme
 * files under a locked compare-and-swap.
 *
 * Directory rules do not allow a plugin to write to theme or plugin files,
 * so this variant is database-only:
 * - Reference updates are applied to database storage (post content,
 *   postmeta, options — theme_mods are options) with the same durable
 *   intent journal and compare-and-swap rollback as the full build; the
 *   journal itself is stored as a WordPress option.
 * - References that exist only inside theme or plugin PHP files are never
 *   modified. They are recorded in the
 *   dune_image_optimizer_manual_reference_updates option and shown to the
 *   administrator on the plugin settings page as "manual update needed".
 */
final class Dune_Image_Reference_Journal {
    const PREFIX='dune_image_optimizer_journal_';
    const NOTICES_OPTION='dune_image_optimizer_manual_reference_updates';
    public static function unresolved() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for unresolved journal options by prefix; must read current state.
        $found=$wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",$wpdb->esc_like(self::PREFIX).'%'));
        return $wpdb->last_error || $found;
    }
    /** Record file-only references for manual updating; never writes to files. */
    private static function record_manual_notices($notices) {
        if(!$notices)return;
        $existing=get_option(self::NOTICES_OPTION,[]);
        if(!is_array($existing))$existing=[];
        $seen=[];
        foreach($existing as $n){if(is_array($n))$seen[(string)($n['file']??'').'|'.(string)($n['old_rel']??'').'|'.(string)($n['new_rel']??'')]=true;}
        foreach($notices as $n){
            $k=$n['file'].'|'.$n['old_rel'].'|'.$n['new_rel'];
            if(isset($seen[$k]))continue;
            $seen[$k]=true;$existing[]=$n;
        }
        update_option(self::NOTICES_OPTION,array_slice($existing,-100),false);
    }
    private static function swap($entry,$reverse=false) {
        global $wpdb;
        if(($entry['type']??'')==='file'){
            // Directory build: theme/plugin files are never written. A file
            // entry can only arrive here from a journal written by the hosted
            // build; treat it as already at its before state (nothing was
            // applied by this build) so recovery is not blocked, and surface
            // it for manual updating instead.
            self::record_manual_notices([['file'=>(string)($entry['path']??''),'old_rel'=>'','new_rel'=>'','time'=>time()]]);
            return true;
        }
        $before=$reverse?$entry['after']:$entry['before'];$after=$reverse?$entry['before']:$entry['after'];
        $allowed=[$wpdb->posts=>['ID','post_content'],$wpdb->postmeta=>['meta_id','meta_value'],$wpdb->options=>['option_id','option_value']];
        if(!isset($allowed[$entry['table']]))return false;
        list($id,$field)=$allowed[$entry['table']];$table=$entry['table'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap update on an allow-listed core table/column; identifiers bound with %i, caching must not intervene.
        $count=$wpdb->query($wpdb->prepare("UPDATE %i SET %i=%s WHERE %i=%d AND BINARY %i=BINARY %s",$table,$field,$after,$id,$entry['id'],$field,$before));
        if($count===1)return true;
        if($count===false)return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying compare-and-swap result on an allow-listed core table/column; identifiers bound with %i.
        $current=$wpdb->get_var($wpdb->prepare("SELECT %i FROM %i WHERE %i=%d",$field,$table,$id,$entry['id']));
        return !$wpdb->last_error&&$current===$after;
    }
    public static function run(&$entries) {
        // The legacy DB-migration caller can arrive here with no second batch after its
        // already-committed replace_live_references() transaction. Treat that replay as
        // an explicit no-op; passing by reference also avoids creating warning-only state.
        if($entries===null||$entries===[])return true;
        if(!is_array($entries))return new WP_Error('dunehost_image_journal','Invalid reference migration plan.');
        return self::locked(function()use($entries){return self::apply($entries);});
    }
    /**
     * Theme migration persists its reviewed plan as the final step. In this
     * directory build the plan's database references are handled by the
     * caller's own database migration; the references that exist only inside
     * theme files are recorded for manual updating and the files themselves
     * are left untouched. The manifest value is returned unchanged.
     */
    public static function apply_theme_manifest_plan($new_value,$old_value) {
        if(!is_array($new_value)||!$new_value)return $new_value;
        $candidate=end($new_value);
        if(!is_array($candidate)||empty($candidate['changes'])||empty($candidate['old_rel'])||empty($candidate['new_rel']))return $new_value;
        $old_last=is_array($old_value)&&$old_value?end($old_value):null;
        if(is_array($old_last)&&$old_last===$candidate)return $new_value;

        $root=wp_normalize_path((string)get_stylesheet_directory());
        $old_rel=ltrim(wp_normalize_path((string)$candidate['old_rel']),'/');
        $new_rel=ltrim(wp_normalize_path((string)$candidate['new_rel']),'/');
        $notices=[];
        foreach((array)$candidate['changes'] as $change){
            if(!is_array($change)||empty($change['file']))continue;
            $path=wp_normalize_path((string)$change['file']);
            $display=($root!==''&&strpos($path,$root.'/')===0)?substr($path,strlen($root)+1):basename($path);
            $notices[]=['file'=>$display,'old_rel'=>$old_rel,'new_rel'=>$new_rel,'time'=>time()];
        }
        self::record_manual_notices($notices);
        return $new_value;
    }
    private static function locked($operation) {
        global $wpdb;
        $name='dunehost_image_journal_'.hash('sha256',$wpdb->prefix);
        $name=substr($name,0,64);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; no core API equivalent.
        if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$name))!=='1')return new WP_Error('dunehost_image_journal_busy','Reference recovery is busy or unavailable; no changes made.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releasing the MySQL advisory lock acquired above.
        try{return $operation();}finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}
    }
    private static function apply($entries) {
        global $wpdb;
        if(self::unresolved())return new WP_Error('dunehost_image_recovery_required','Unresolved reference journal requires recovery before further migration or deletion.');
        // Partition the plan: database entries are applied below; file entries
        // are never written by this build and are reported for manual updating.
        $db_entries=[];$notices=[];
        foreach($entries as $entry){
            if(is_array($entry)&&($entry['type']??'')==='file'){
                $notices[]=['file'=>(string)($entry['path']??''),'old_rel'=>'','new_rel'=>'','time'=>time()];
            }else{
                $db_entries[]=$entry;
            }
        }
        self::record_manual_notices($notices);
        if(!$db_entries)return true;
        $key=self::PREFIX.wp_generate_uuid4();
        // Intent precedes every write, so even abrupt termination preserves before/after state.
        if(!add_option($key,['entries'=>$db_entries,'created'=>time()],'',false))return new WP_Error('dunehost_image_journal','Could not persist reference recovery journal.');
        $ok=true;
        foreach($db_entries as $entry){if(!self::swap($entry)){$ok=false;break;}}
        if(!$ok){
            $recovered=true;
            foreach(array_reverse($db_entries) as $entry){
                // An untouched entry is already at before; reverse swap recognizes it.
                if(!self::swap($entry,true))$recovered=false;
            }
            if($recovered)delete_option($key);
            wp_cache_flush();
            return new WP_Error('dunehost_image_reference_conflict',$recovered?'Reference migration failed and was rolled back; both images preserved.':'Reference migration interrupted/conflicted; journal retained and deletion blocked.');
        }
        if(!delete_option($key))return new WP_Error('dunehost_image_journal','Migration applied but journal finalization failed; deletion remains blocked.');
        wp_cache_flush();return true;
    }
    public static function recover($key) {
        return self::locked(function()use($key){return self::restore($key);});
    }
    private static function restore($key) {
        if(strpos($key,self::PREFIX)!==0)return new WP_Error('dunehost_image_journal','Invalid recovery journal.');
        $journal=get_option($key);if(!is_array($journal)||!isset($journal['entries']))return new WP_Error('dunehost_image_journal','Recovery journal unavailable.');
        foreach(array_reverse($journal['entries']) as $entry)if(!self::swap($entry,true))return new WP_Error('dunehost_image_conflict','Competing edit preserved; manual reconciliation required.');
        wp_cache_flush();return delete_option($key);
    }
}
add_filter('pre_update_option_dune_image_optimizer_theme_migrations',['Dune_Image_Reference_Journal','apply_theme_manifest_plan'],10,2);
