<?php
if (!defined('ABSPATH')) exit;

/** Private backup/export allocation. The operator must verify additional web aliases. */
final class Dune_Image_Private_Storage {
    public static function allocate($temporary=false) {
        $root=defined('DUNE_IMAGE_BACKUP_DIR')?realpath(DUNE_IMAGE_BACKUP_DIR):false;
        if(!$root||!is_dir($root)||!wp_is_writable($root))return new WP_Error('dunehost_image_private_storage','Configure writable private DUNE_IMAGE_BACKUP_DIR outside every served root.');
        $uploads=wp_upload_dir();
        // Resolve web roots through WordPress functions rather than raw path
        // constants: site root via get_home_path(), content directory derived
        // from this file's location inside the plugin (plugins/content dirs).
        if(!function_exists('get_home_path'))require_once ABSPATH.'wp-admin/includes/file.php';
        foreach([get_home_path(),dirname(plugin_dir_path(__FILE__),3),$uploads['basedir']??'',isset($_SERVER['DOCUMENT_ROOT'])?sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT'])):''] as $web){
            $web=$web?realpath($web):false;
            if($web&&($root===$web||strpos($root,$web.DIRECTORY_SEPARATOR)===0))return new WP_Error('dunehost_image_private_storage','Backup/export storage must not be web served.');
        }
        $file=$root.DIRECTORY_SEPARATOR.'dune-'.wp_generate_uuid4().'.backup';
        $mask=umask(0077);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Atomic exclusive ('x') creation of a private file under a restrictive umask; WP_Filesystem has no exclusive-create mode.
        try {$handle=@fopen($file,'x+b');} finally {umask($mask);}
        if(!$handle)return new WP_Error('dunehost_image_private_storage','Could not allocate private file.');
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the exclusive-create handle above.
        if(!@chmod($file,0600) /* phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforcing owner-only 0600 on private storage; WP_Filesystem cannot guarantee local permission bits. */ ||((fileperms($file)&0077)!==0)){wp_delete_file($file);return new WP_Error('dunehost_image_private_storage','Private file permissions could not be enforced.');}
        if($temporary)register_shutdown_function(static function()use($file){if(is_file($file))wp_delete_file($file);});
        return $file;
    }
}
