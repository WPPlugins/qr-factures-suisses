<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;
$id=absint($_GET['facture'] ?? 0);
$record=null; $doc=null; $initialRows=[];
if ($id) {
    try { $record=Storage::record($id); }
    catch (\DomainException $e) { wp_die(esc_html($e->getMessage()),'', ['response'=>404]); }
    $doc=$record['document'];
    $models=['snapshot'=>['name'=>'Présentation enregistrée · '.($doc['model_name'] ?? 'Modèle principal'),'style'=>$doc['design']]]+$models;
    foreach ($doc['rows'] as $row) {
        $initialRows[]=['qty'=>Invoice::quantity($row['qty']),'price'=>number_format($row['price']/100,2,'.',''),
            'rate'=>Invoice::quantity($row['rate']),'label'=>$row['label'],'included'=>$row['included'] ?? false,'extra'=>$row['extra'] ?? []];
    }
}
$requested=sanitize_key($_GET['modele'] ?? 'standard');
$chosen=$id?'snapshot':(isset($models[$requested])?$requested:'standard');
?>
<?php if(!$issuer && !$doc): ?><p class="notice notice-info inline"><a href="<?php echo esc_url(url('entreprise')); ?>">Renseigne ton entreprise</a> pour pouvoir émettre une facture.</p><?php endif; ?>
<div class="q-invoice-editor"><section>
<?php $form($id ? 'edit_invoice' : 'issue'); ?>
<?php if ($record): ?><input type="hidden" name="invoice_id" value="<?php echo (int) $id; ?>"><input type="hidden" name="revision" value="<?php echo (int)$record['revision']; ?>"><?php endif; ?>
<input type="hidden" name="token" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
<h2><?php echo $id ? 'Modifier la facture '.esc_html($record['invoice_no']) : 'Nouvelle facture'; ?></h2>
<fieldset class="q-model-picker" id="q-model"><legend>Modèle de facture</legend><div class="q-model-grid">
<?php foreach($models as $modelId=>$model):
    $spec=$model['style'];
    $proof=$modelId==='snapshot' ? pdfUrl($id,true) : modelPdfUrl($modelId);
    $custom=array_diff($spec['columns'],array_keys(Invoice::COLUMNS));
    $extra=[];
    foreach($custom as $key) $extra[$key]=$spec['labels'][$key];
?>
<div class="q-model-card"><label><span class="q-sheet" data-pdf="<?php echo esc_url($proof); ?>" aria-hidden="true">
<canvas hidden></canvas><span>Aperçu du PDF</span></span>
<span class="q-model-name"><input type="radio" name="model_id" value="<?php echo esc_attr($modelId); ?>" <?php checked($modelId,$chosen); ?> data-subject="<?php echo isset($spec['imported']['fields']['subject'])?1:0; ?>" data-intro="<?php echo isset($spec['imported']['fields']['intro'])?1:0; ?>" data-extra="<?php echo esc_attr(wp_json_encode((object)$extra)); ?>" data-rate="<?php echo esc_attr(str_replace('.',',',$spec['default_rate'] ?? '8.1')); ?>" data-label="<?php echo esc_attr($spec['labels']['label']); ?>"><?php echo esc_html($model['name']); ?></span></label>
<a class="q-enlarge" href="<?php echo esc_url($proof); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr('Agrandir le modèle '.$model['name']); ?>">Agrandir</a></div>
<?php endforeach; ?></div></fieldset>
<details class="q-meta"><summary>Numéro et date de la facture</summary><div class="q-two">
<label>Numéro de facture<input name="number" maxlength="48" value="<?php echo esc_attr($record['invoice_no'] ?? ''); ?>" placeholder="Automatique selon le modèle"></label>
<label>Date de facture<input type="date" required name="date" value="<?php echo esc_attr($doc['date'] ?? current_time('Y-m-d')); ?>"></label></div></details>
<h3>Client</h3>
<div id="q-client-entry" data-nonce="<?php echo esc_attr(wp_create_nonce('algoria_qr_clients')); ?>" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
<?php $client=$doc['client'] ?? [];
if (!$id && isset($_GET['client_id'])) {
    try { $client=ClientBook::get(absint($_GET['client_id'])); } catch (\DomainException $e) { echo '<p>Client introuvable dans le carnet.</p>'; }
} elseif (!$id && isset($_GET['reprendre'])) {
    try { $client=loadDocument(absint($_GET['reprendre']))['client']; } catch (\DomainException $e) { echo '<p>Client introuvable.</p>'; }
}
$address('client',$client,true); ?>
<div class="q-save-client"><button type="button" class="button" id="q-save-client">Enregistrer dans le carnet</button>
<span id="q-client-status" role="status"></span></div></div>
<div id="q-import-texts"><?php foreach(['subject'=>['Objet de la facture',100],'intro'=>['Introduction',220]] as $key=>[$caption,$limit]): ?>
<label class="q-field" hidden><?php echo esc_html($caption); ?><input name="<?php echo esc_attr($key); ?>" maxlength="<?php echo (int) $limit; ?>" value="<?php echo esc_attr($doc[$key] ?? ''); ?>"></label>
<?php endforeach; ?></div>
<h3>Prestations</h3><p class="q-help">Coche « TVA incluse » si le prix saisi comprend déjà la taxe. Pour déduire un acompte ou une remise, saisis un prix négatif (par exemple −300).</p>
<div id="q-items" data-rows="<?php echo esc_attr(wp_json_encode($initialRows)); ?>"></div>
<template id="q-item"><div class="q-item">
<label><span class="q-item-label">Prestation</span><input data-key="label" maxlength="190" required></label>
<label>Quantité<input data-key="qty" inputmode="decimal" value="1" required></label>
<label><span class="q-price-label">Prix unitaire HT</span><input data-key="price" inputmode="text" placeholder="0.00" required></label>
<label>TVA (%)<input data-key="rate" inputmode="decimal" value="<?php echo esc_attr(str_replace('.',',',$models[$chosen]['style']['default_rate'])); ?>" required></label>
<label class="q-included"><input type="checkbox" data-key="included" value="1"> TVA incluse</label>
<div class="q-extra-fields"></div>
<button type="button" class="button q-remove" aria-label="Retirer la prestation">Retirer</button>
</div></template>
<button type="button" class="button" id="q-add">Ajouter une prestation</button>
<div class="q-total" aria-live="polite"><span>Total à payer</span><strong id="q-total">CHF 0.00</strong></div>
<button class="button button-primary" <?php disabled(!$issuer && !$doc,true); ?>><?php echo $id?'Enregistrer les modifications':'Créer la facture'; ?></button></form>
</section><aside class="q-proof q-invoice-proof" data-live-proof>
<h3>Aperçu de la facture</h3><?php require __DIR__.'/invoice-reader.php'; ?>
</aside></div>
