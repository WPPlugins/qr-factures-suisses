<?php
/**
 * Plugin Name: QR-factures suisses par Algoria
 * Description: Saisissez vos prestations et créez des factures PDF personnalisées avec une section de paiement suisse.
 * Version: 1.7.2
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * Author: Algoria
 * Text Domain: qr-factures-suisses
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * License: GPL-2.0-or-later
 */
namespace Algoria\Factures;
defined('ABSPATH') || exit;

define('ALGORIA_QR_PLUGIN_FILE', __FILE__);

function dependencies(): void
{
    foreach (['bcmath','dom','gd','iconv','mbstring'] as $extension) {
        if (!extension_loaded($extension)) throw new \DomainException(esc_html("L’extension PHP $extension doit être activée sur l’hébergement."));
    }
    require_once __DIR__.'/vendor/autoload.php';
    require_once __DIR__.'/src/Invoice.php';
    require_once __DIR__.'/src/FormInput.php';
    require_once __DIR__.'/src/Pdf.php';
    require_once __DIR__.'/src/Storage.php';
    require_once __DIR__.'/src/ClientBook.php';
}

function table(): string
{
    global $wpdb;
    return $wpdb->prefix.'algoria_qr_factures';
}

register_activation_hook(__FILE__, function () {
    try { dependencies(); Storage::install(); }
    catch (\Throwable $e) { wp_die(esc_html($e->getMessage())); }
});

add_action('admin_menu', function () {
    add_menu_page('QR-factures','QR-factures','manage_options','algoria-factures',__NAMESPACE__.'\\screen','dashicons-media-spreadsheet',57);
});
add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_algoria-factures') return;
    wp_enqueue_style('algoria-qr',plugins_url('assets/admin.css',__FILE__),[],'1.7.2');
    wp_enqueue_script('algoria-qr',plugins_url('assets/admin.js',__FILE__),[],'1.7.2',true);
    $tab=sanitize_key(wp_unslash($_GET['tab'] ?? ''));
    if ($tab === 'modele') {
        wp_enqueue_script('algoria-qr-logo',plugins_url('assets/logo.js',__FILE__),[],'1.7.2',true);
    }
    if (in_array($tab,['','nouvelle','modele','factures'],true)) {
        wp_enqueue_script('algoria-qr-gallery',plugins_url('assets/gallery.js',__FILE__),[],'1.7.2',true);
    }
    if (in_array($tab,['','nouvelle','factures'],true)) {
        wp_enqueue_script('algoria-qr-viewer',plugins_url('assets/invoice-view.js',__FILE__),[],'1.7.2',true);
    }
    if ($tab === '' || $tab === 'nouvelle') {
        wp_enqueue_script('algoria-qr-clients',plugins_url('assets/clients.js',__FILE__),[],'1.7.2',true);
    }
});

function access(): void
{
    if (!current_user_can('manage_options')) wp_die('Accès réservé à l’administration.', '', ['response'=>403]);
    dependencies();
    Storage::install();
}
function url(string $tab, array $args=[]): string
{
    return add_query_arg(['page'=>'algoria-factures','tab'=>$tab]+$args, admin_url('admin.php'));
}
function loadDocument(int $id): array
{
    global $wpdb;
    $raw=$wpdb->get_var($wpdb->prepare('SELECT document FROM %i WHERE id=%d',table(),$id));
    if (!$raw) throw new \DomainException('Facture introuvable.');
    return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
}
function uploadedLogo(string $previous, array $input): string
{
    $error=absint($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) return !empty($input['remove_logo']) ? '' : $previous;
    // PHP supplies the temporary filename. Validate its upload origin before reading the file.
    $path=$_FILES['logo']['tmp_name'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) || filesize($path)>3*1024*1024) {
        throw new \DomainException('Choisis une image PNG ou JPEG de 3 Mo maximum.');
    }
    $info=@getimagesize($path);
    if (!$info || !in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true) || $info[0]*$info[1]>12000000) {
        throw new \DomainException('Le logo doit être un PNG ou JPEG de 12 mégapixels maximum.');
    }
    $image=@imagecreatefromstring(file_get_contents($path));
    if (!$image) throw new \DomainException('Cette image est illisible.');
    $scale=min(1,900/$info[0],420/$info[1]);
    $w=max(1,(int)round($info[0]*$scale)); $h=max(1,(int)round($info[1]*$scale));
    $small=imagecreatetruecolor($w,$h);
    imagefill($small,0,0,imagecolorallocate($small,255,255,255));
    imagecopyresampled($small,$image,0,0,0,0,$w,$h,$info[0],$info[1]);
    ob_start(); imagepng($small,null,8); return base64_encode(ob_get_clean());
}
function pdfResponse(string $bytes, string $filename, bool $inline): never
{
    nocache_headers(); header('X-Content-Type-Options: nosniff');
    header('Content-Type: application/pdf');
    header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.sanitize_file_name($filename).'"');
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- These are the generated PDF bytes in an application/pdf response.
    echo $bytes;
    exit;
}
function samplePdf(array $style, array $metadata = []): string
{
    $sample=Invoice::sample($style, $metadata+['date'=>current_time('Y-m-d')]);
    $issuer=get_option('algoria_qr_issuer',[]);
    if ($issuer) $sample['issuer']=$issuer;
    return Pdf::render($sample,1);
}
function submit(): void
{
    access();
    check_admin_referer('algoria_qr_manage');
    try {
        $input=FormInput::submitted();
        $mode=$input['mode'] ?? '';
        $issuer=(array)get_option('algoria_qr_issuer',[]);
        switch ($mode) {
        case 'client':
            ClientBook::save((array)($input['client'] ?? []),absint($input['client_id'] ?? 0),(string)($input['previous'] ?? ''));
            $redirect=url('clients',['saved'=>1]); break;
        case 'issuer':
            update_option('algoria_qr_issuer', Invoice::issuer((array)($input['issuer'] ?? [])),false);
            $redirect=url('entreprise',['saved'=>1]); break;
        case 'design':
        case 'preview':
            $id=(string)($input['model_id'] ?? 'standard');
            $creating=!empty($input['new_model']);
            $source=(string)($input['source_model'] ?? '');
            $old=$creating && $source==='' ? Invoice::defaults() : Storage::model($creating ? $source : $id)['style'];
            if (isset($old['imported'])) throw new \DomainException('Ouvre l’éditeur du modèle importé.');
            $new=Invoice::design($input,uploadedLogo($old['logo'],$input));
            if ($mode==='preview') {
                pdfResponse(samplePdf($new,['number'=>$input['sample_number'] ?? '', 'date'=>$input['sample_date'] ?? current_time('Y-m-d')]),'Apercu-exemple.pdf',true);
            }
            $name=Invoice::text($input['model_name'] ?? 'Modèle principal',80,'Nom du modèle');
            Storage::save($id,$name,$new,$creating);
            $draft=(string)($input['draft_id'] ?? '');
            $redirect=url('modele',['saved'=>1,'brouillon_enregistre'=>wp_is_uuid($draft,4) ? $draft : '']); break;
        case 'invoice_preview':
            $id=absint($input['invoice_id'] ?? 0);
            $original=$id ? Storage::record($id)['document'] : null;
            $invoice=Storage::compose($input,$issuer,$original,true);
            pdfResponse(Pdf::render($invoice,$id,true),'Apercu-de-saisie.pdf',true);
        case 'edit_invoice':
            $id=absint($input['invoice_id'] ?? 0);
            Storage::edit($id,absint($input['revision'] ?? 0),$input);
            $redirect=url('factures',['issued'=>$id]); break;
        case 'invoice_state':
            Storage::setState(absint($input['invoice_id'] ?? 0),(string)($input['previous'] ?? ''),(string)($input['state'] ?? ''));
            $redirect=url('factures',['liste'=>max(1,absint($input['liste'] ?? 1)),'saved'=>1]); break;
        case 'issue':
            $id=Storage::issue((string)($input['token'] ?? ''), $input, $issuer);
            $redirect=url('factures',['issued'=>$id]); break;
        default:
            $redirect=apply_filters('algoria_qr_form_redirect',null,$mode,$input);
            if (!is_string($redirect)) throw new \DomainException('Action inconnue.');
        }
        wp_safe_redirect($redirect,303); exit;
    } catch (\DomainException $e) {
        wp_die(esc_html($e->getMessage()),'QR-factures',['response'=>422,'back_link'=>true]);
    } catch (\Throwable $e) {
        wp_die('Le PDF ou la facture n’a pas pu être créé. Vérifie la configuration PHP et les données saisies.','QR-factures',['response'=>500,'back_link'=>true]);
    }
}
add_action('admin_post_algoria_qr_submit',__NAMESPACE__.'\\submit');
add_action('wp_ajax_algoria_qr_clients',function () {
    access();
    check_ajax_referer('algoria_qr_clients');
    try {
        $input=FormInput::submitted();
        if (($input['operation'] ?? '') === 'save') {
            $client=ClientBook::save((array)($input['client'] ?? []),absint($input['client_id'] ?? 0),(string)($input['previous'] ?? ''));
            wp_send_json_success($client);
        }
        wp_send_json_success(ClientBook::page((string)($input['query'] ?? ''),min(1000000,absint($input['list_page'] ?? 1))));
    } catch (\DomainException $e) { wp_send_json_error($e->getMessage(),422); }
});
function modelPdfUrl(string $id): string
{
    return add_query_arg(['action'=>'algoria_qr_model_pdf','id'=>$id,'_wpnonce'=>wp_create_nonce('algoria_qr_model_pdf_'.$id)],admin_url('admin-post.php'));
}
add_action('admin_post_algoria_qr_model_pdf',function () {
    access();
    $id=sanitize_key(wp_unslash($_GET['id'] ?? ''));
    check_admin_referer('algoria_qr_model_pdf_'.$id);
    try {
        pdfResponse(samplePdf(Storage::model($id)['style']),'Apercu-modele.pdf',true);
    } catch (\DomainException $e) { wp_die(esc_html($e->getMessage()),'QR-factures',['response'=>404]); }
});
add_action('admin_post_algoria_qr_pdf',function () {
    access();
    $id=absint($_GET['id'] ?? 0); check_admin_referer('algoria_qr_pdf_'.$id);
    try {
        $invoice=loadDocument($id);
        $name='Facture-'.$invoice['issuer']['name'].'-'.Invoice::number($invoice,$id).'.pdf';
        pdfResponse(Pdf::render($invoice,$id),$name,sanitize_key(wp_unslash($_GET['vue'] ?? ''))==='apercu');
    } catch (\DomainException $e) { wp_die(esc_html($e->getMessage()),'QR-factures',['response'=>404]); }
});
function pdfUrl(int $id, bool $inline=false): string
{
    $args=['action'=>'algoria_qr_pdf','id'=>$id,'_wpnonce'=>wp_create_nonce('algoria_qr_pdf_'.$id)];
    if ($inline) $args['vue']='apercu';
    return add_query_arg($args,admin_url('admin-post.php'));
}
function screen(): void
{
    access();
    require __DIR__.'/src/screen.php';
}
