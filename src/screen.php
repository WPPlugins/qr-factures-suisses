<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;
global $wpdb;
$issuer=(array)get_option('algoria_qr_issuer',[]);
$models=Storage::listing();
$editing=isset($_GET['modifier']) || isset($_GET['creer']) || isset($_GET['copier']);
$creating=isset($_GET['creer']) || isset($_GET['copier']);
$source=sanitize_key($_GET['copier'] ?? '');
$selected=sanitize_key($_GET['modifier'] ?? ($source ?: 'standard'));
if (!isset($models[$selected])) wp_die('Modèle introuvable.', '', ['response'=>404]);
$style=$creating && !$source ? Invoice::defaults() : ($editing ? Storage::model($selected)['style'] : $models[$selected]['style']);
$tabs=['nouvelle'=>'Nouvelle facture','factures'=>'Factures enregistrées','clients'=>'Clients','modele'=>'Modèles de facture','entreprise'=>'Mon entreprise'];
$tab=sanitize_key($_GET['tab'] ?? ($issuer ? 'nouvelle' : 'entreprise'));
if (!isset($tabs[$tab])) $tab='nouvelle';
$form=function(string $mode) {
    echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'" class="q-form">';
    wp_nonce_field('algoria_qr_manage');
    echo '<input type="hidden" name="action" value="algoria_qr_submit"><input type="hidden" name="mode" value="'.esc_attr($mode).'">';
};
$field=function(string $name,string $label,string $value='',int $max=70,bool $required=true) {
    echo '<label class="q-field"><span>'.esc_html($label).'</span><input type="text" name="'.esc_attr($name).'" value="'.esc_attr($value).'" maxlength="'.(int)$max.'" '.($required?'required':'').'></label>';
};
$address=function(string $prefix,array $a,bool $picker=false) use($field) {
    $limits=['name'=>70,'street'=>70,'house'=>16,'zip'=>16,'city'=>35,'country'=>2];
    echo '<div class="q-address">';
    foreach (Invoice::ADDRESS as $k=>$label) {
        if ($picker && $k==='name') { ?>
            <div class="q-client-combo"><div class="q-title-row">
            <label for="q-client-name"><?php echo esc_html($label); ?></label>
            <button type="button" class="button-link" id="q-browse-clients" aria-controls="q-client-options" aria-expanded="false">Choisir dans le carnet</button></div>
            <input id="q-client-name" data-id="<?php echo esc_attr($a['id'] ?? ''); ?>" data-previous="<?php echo esc_attr($a['fingerprint'] ?? ''); ?>" type="text" name="client[name]" value="<?php echo esc_attr($a['name'] ?? ''); ?>" maxlength="70" required role="combobox" aria-autocomplete="list" aria-controls="q-client-options" aria-expanded="false" autocomplete="off">
            <div class="q-client-popup" hidden><ul id="q-client-options" role="listbox" aria-label="Clients du carnet"></ul>
            <p class="q-search-message" role="status"></p><button type="button" id="q-more-clients" class="button-link" hidden>Afficher la suite</button></div></div>
        <?php } else {
            $field($prefix.'['.$k.']',$label,$a[$k] ?? ($k==='country'?'CH':''),$limits[$k],$k!=='house');
        }
    }
    echo '</div>';
};
$option=function(string $key,array $choices) use($style) {
    echo '<select name="'.esc_attr($key).'">';
    foreach ($choices as $v=>$label) echo '<option value="'.esc_attr($v).'" '.selected($style[$key],$v,false).'>'.esc_html($label).'</option>';
    echo '</select>';
};
$range=function(string $key,string $label,int $min,int $max,string $unit) use($style) {
    echo '<label class="q-range"><span>'.esc_html($label).'</span><output>'.(int)$style[$key].' '.esc_html($unit).'</output><input type="range" name="'.esc_attr($key).'" min="'.(int)$min.'" max="'.(int)$max.'" value="'.(int)$style[$key].'" data-unit="'.esc_attr($unit).'"></label>';
};
?>
<div class="wrap q-app" data-draft-scope="<?php echo esc_attr(site_url().'/'.get_current_user_id()); ?>">
<h1>QR-factures suisses</h1>
<nav class="q-nav" aria-label="Facturation"><?php foreach($tabs as $k=>$label): ?>
<a href="<?php echo esc_url(url($k)); ?>" <?php echo $k===$tab?'aria-current="page"':''; ?>><?php echo esc_html($label); ?></a>
<?php endforeach; ?></nav>
<?php if(isset($_GET['saved'])): ?><p class="notice notice-success inline">Modifications enregistrées.</p><?php endif; ?>
<?php if($tab==='entreprise'): $form('issuer'); ?>
<h2>Mon entreprise</h2><p class="q-help">Ces coordonnées apparaissent sur les nouvelles factures et dans leur QR de paiement.</p>
<?php $address('issuer',$issuer); ?>
<h3>Coordonnées de facturation</h3><div class="q-two">
<?php $field('issuer[iban]','IBAN ou QR-IBAN',$issuer['iban'] ?? '',40); $field('issuer[vat_id]','N° TVA (facultatif)',$issuer['vat_id'] ?? '',32,false); ?>
</div>
<details><summary>Préfixe de référence QR fourni par la banque</summary>
<?php $field('issuer[prefix]','Préfixe numérique (facultatif)',$issuer['prefix'] ?? '',11,false); ?>
</details><button class="button button-primary">Enregistrer l’entreprise</button></form>
<?php elseif($tab==='clients'):
require __DIR__.'/clients-screen.php';
elseif($tab==='nouvelle'):
require __DIR__.'/invoice-screen.php';
elseif($tab==='factures'):
require __DIR__.'/invoice-list.php';
elseif(isset($_GET['importer']) || ($editing && isset($style['imported']))):
if (has_action('algoria_qr_model_editor')) {
    do_action('algoria_qr_model_editor',compact('style','editing','creating','selected','models','form','field'));
} else { ?>
<p><a href="<?php echo esc_url(url('modele')); ?>">← Tous les modèles</a></p>
<section class="q-form q-plus-offer">
<h2><span class="q-star" aria-hidden="true">★</span> Créer un modèle avec ma facture</h2>
<p>QR-factures Plus reprend la présentation de ton PDF. Une fois le modèle créé, tu peux le réutiliser pour d’autres clients.</p>
<p class="q-plus-price"><strong>19 CHF</strong> / mois pour ce site</p>
<p>Le paiement se fait sur Stripe après l’installation. L’abonnement se renouvelle chaque mois. Tu peux le résilier pour la fin de la période payée.</p>
<?php
$plus_file='qr-factures-suisses-plus/qr-factures-suisses-plus.php';
$plus_ready=file_exists(WP_PLUGIN_DIR.'/'.$plus_file);
$plus_allowed=version_compare(get_bloginfo('version'),'6.5','>=') && wp_parse_url(home_url(),PHP_URL_SCHEME)==='https';
if (!$plus_allowed): ?>
<p class="notice notice-warning inline">Pour utiliser Plus, ton site doit être en HTTPS et utiliser WordPress 6.5 ou plus récent.</p>
<?php endif; ?>
<ol class="q-plus-steps">
<?php if (!$plus_ready): ?>
<li><strong>Récupère le module Plus</strong><p>Conserve le fichier ZIP fermé. Le téléchargement est gratuit.</p>
<a class="button button-primary" href="https://app-demo.ch/qr-factures-plus/" target="_blank" rel="noopener noreferrer">Obtenir QR-factures Plus ↗</a></li>
<li><strong>Installe le ZIP dans WordPress</strong>
<?php if (current_user_can('upload_plugins')): ?>
<p>Choisis le ZIP, clique sur « Installer maintenant », puis sur « Activer l’extension ».</p>
<a class="button" href="<?php echo esc_url(self_admin_url('plugin-install.php?tab=upload')); ?>" target="_blank" rel="noopener">Téléverser le ZIP dans WordPress ↗</a>
<?php else: ?><p>Demande à l’administrateur du site d’installer et d’activer le module.</p><?php endif; ?></li>
<?php else: ?>
<li><strong>Plus est déjà installé.</strong>
<?php if (current_user_can('activate_plugins')): ?>
<p>Active « QR-factures suisses Plus » dans tes extensions.</p><a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(self_admin_url('plugins.php')); ?>">Ouvrir les extensions ↗</a>
<?php else: ?><p>Demande son activation à l’administrateur du site.</p><?php endif; ?></li>
<?php endif; ?>
<li><strong>Abonne-toi sur ce site</strong><p>Après l’activation, reviens ici pour payer sur Stripe et ouvrir l’import de PDF.</p>
<a class="button" href="<?php echo esc_url(url('modele',['importer'=>1])); ?>">J’ai activé Plus, continuer</a></li>
</ol>
<p class="q-help">Tu peux continuer à créer tes modèles manuellement et à générer tes QR-factures gratuitement.</p>
</section>
<?php }
elseif(!$editing): ?>
<div class="q-title-row q-library-head"><h2>Modèles de facture</h2><div class="q-model-actions"><a class="button q-plus-action" href="<?php echo esc_url(url('modele',['importer'=>1])); ?>"><span aria-hidden="true">★</span> Créer un modèle avec ma facture <span class="q-plus-tag">Plus</span></a> <a class="button button-primary" href="<?php echo esc_url(url('modele',['creer'=>1])); ?>">Créer un modèle</a></div></div>
<?php $added=$models[sanitize_key($_GET['importe'] ?? '')]['name'] ?? ''; if ($added): ?>
<p class="notice notice-success inline" role="status">Le modèle « <?php echo esc_html($added); ?> » est prêt. <a href="<?php echo esc_url(url('nouvelle',['modele'=>sanitize_key($_GET['importe'])])); ?>">Créer une facture avec ce modèle</a></p>
<?php endif; ?>
<ul class="q-library"><?php foreach($models as $modelId=>$model):
$proofUrl=modelPdfUrl($modelId); ?>
<li><a class="q-sheet" href="<?php echo esc_url($proofUrl); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr('Ouvrir l’aperçu PDF du modèle '.$model['name']); ?>">
<canvas hidden aria-hidden="true"></canvas><span>Voir l’aperçu PDF</span></a>
<div class="q-card-body"><h3><?php echo esc_html($model['name']); ?></h3><small><?php echo count($model['style']['columns']); ?> colonnes · TVA <?php echo esc_html(str_replace('.',',',$model['style']['default_rate'])); ?> %</small>
<div class="q-model-actions"><a class="button" href="<?php echo esc_url(url('modele',['modifier'=>$modelId])); ?>">Modifier</a> <a href="<?php echo esc_url(url('modele',['copier'=>$modelId])); ?>">Dupliquer</a></div></div></li>
<?php endforeach; ?></ul>
<?php else:
$modelName = $creating ? ($source ? $models[$source]['name'].' (copie)' : 'Nouveau modèle') : $models[$selected]['name'];
$draft=sanitize_key($_GET['brouillon'] ?? '');
if (!wp_is_uuid($draft,4)) $draft=wp_generate_uuid4();
?>
<p><a href="<?php echo esc_url(url('modele')); ?>">← Tous les modèles</a></p>
<div class="q-editor"><section><?php $form('design'); ?><h2><?php echo $creating?'Créer un modèle':'Modifier le modèle'; ?></h2>
<input type="hidden" name="model_id" value="<?php echo esc_attr($creating ? $draft : $selected); ?>">
<input type="hidden" name="draft_id" value="<?php echo esc_attr($draft); ?>">
<?php if ($creating): ?><input type="hidden" name="new_model" value="1"><input type="hidden" name="source_model" value="<?php echo esc_attr($source); ?>"><?php endif; ?>
<?php $field('model_name','Nom du modèle',mb_substr($modelName,0,80),80); ?>
<?php $field('title','Titre de la facture',$style['title'],38); ?>
<details class="q-meta"><summary>Numéro et date de la facture</summary>
<?php $field('number_pattern','Format du numéro automatique',$style['number_pattern'],36); ?>
<p class="q-help">{AAAA} représente l’année, {N} le numéro séquentiel. Exemple : FAC/{AAAA}/{N}.</p>
<div class="q-two"><label>Numéro pour l’aperçu<input name="sample_number" maxlength="48" placeholder="Automatique"></label>
<label>Date de l’aperçu<input type="date" name="sample_date" required value="<?php echo esc_attr(current_time('Y-m-d')); ?>"></label></div>
<p class="q-help">Le numéro et la date de chaque facture peuvent aussi être saisis à sa création.</p></details>
<h3>Logo</h3>
<div id="q-logo">
<img id="q-logo-image" alt="Logo du modèle" <?php if($style['logo']): ?>src="<?php echo esc_attr('data:image/png;base64,'.$style['logo']); ?>"<?php else: ?>hidden<?php endif; ?>>
<label class="q-field">Importer une image PNG ou JPEG <input name="logo" type="file" accept="image/png,image/jpeg"></label>
<label id="q-logo-remove" <?php echo !$style['logo']?'hidden':''; ?>><input type="checkbox" name="remove_logo" value="1"> Retirer le logo</label>
<p class="q-logo-status" role="status"></p>
<label class="q-field">Position du logo par rapport au titre<?php $option('logo_layout',['above'=>'Au-dessus du titre','inline'=>'Sur la même ligne que le titre']); ?></label>
<label class="q-field" id="q-logo-side">Côté du logo<?php $option('logo_side',['left'=>'À gauche du titre','right'=>'À droite du titre']); ?></label>
<div id="q-logo-position"><?php $range('logo_x','Position sur la ligne',0,100,'%'); ?></div>
<?php $range('logo_w','Taille du logo (côté le plus long)',8,75,'mm'); $range('logo_offset','Décalage horizontal',-90,90,'mm'); $range('logo_y','Décalage vers le bas',0,18,'mm'); ?>
</div>
<h3>Tableau des prestations</h3>
<div class="q-two"><label>Couleur d’accent<input type="color" name="color" value="<?php echo esc_attr($style['color']); ?>"></label>
<label>Style du tableau<?php $option('style',['bandes'=>'Lignes alternées','lignes'=>'Traits horizontaux','grille'=>'Grille']); ?></label>
<label>Espacement<?php $option('density',['compact'=>'Compact','normal'=>'Normal','aere'=>'Aéré']); ?></label>
<label>Police<?php $option('font',['Helvetica'=>'Helvetica','Times'=>'Times','Courier'=>'Courier']); ?></label></div>
<label class="q-field q-rate">TVA par défaut (%)<input name="default_rate" inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,2})?" required value="<?php echo esc_attr(str_replace('.',',',$style['default_rate'])); ?>"></label>
<p class="q-help">Ce taux est proposé pour chaque prestation. Tu peux l’ajuster ligne par ligne.</p>
<h4>Colonnes</h4><p class="q-help">Renomme les colonnes, change leur ordre avec les flèches ou masque les détails de prix.</p>
<input type="hidden" name="visible[]" value="">
<?php $order=$style['order']; ?>
<input type="hidden" name="order" value="<?php echo esc_attr(implode(',',$order)); ?>">
<div id="q-columns"><?php foreach($order as $k): ?><div data-column="<?php echo esc_attr($k); ?>" class="q-column">
<label><?php echo esc_html(Invoice::COLUMNS[$k] ?? 'Colonne personnalisée'); ?><input name="labels[<?php echo esc_attr($k); ?>]" maxlength="24" value="<?php echo esc_attr($style['labels'][$k]); ?>" required></label>
<?php if(in_array($k,['qty','price'],true)): ?><label><input type="checkbox" name="visible[]" value="<?php echo esc_attr($k); ?>" <?php checked(in_array($k,$style['columns'],true),true); ?>> Afficher</label><?php endif; ?>
<?php if (!isset(Invoice::COLUMNS[$k])): ?><button class="button-link-delete" data-remove-column type="button">Retirer</button><?php endif; ?>
<span class="q-arrows"><button type="button" class="button" data-move="-1" aria-label="Avancer la colonne <?php echo esc_attr($style['labels'][$k]); ?>">↑</button> <button type="button" class="button" data-move="1" aria-label="Reculer la colonne <?php echo esc_attr($style['labels'][$k]); ?>">↓</button></span></div><?php endforeach; ?></div>
<button type="button" class="button" id="q-add-column" data-max="<?php echo (int) Invoice::MAX_EXTRA_COLUMNS; ?>">Ajouter une colonne</button>
<template id="q-new-column"><div class="q-column"><label>Colonne personnalisée<input maxlength="24" required></label>
<button type="button" class="button-link-delete" data-remove-column>Retirer</button>
<span class="q-arrows"><button type="button" class="button" data-move="-1" aria-label="Avancer cette colonne">↑</button><button type="button" class="button" data-move="1" aria-label="Reculer cette colonne">↓</button></span></div></template>
<?php $field('note','Mention sous le total (facultatif)',$style['note'],160,false); ?>
<button class="button button-primary">Enregistrer le modèle</button></form></section>
<aside class="q-proof"><div class="q-title-row"><h3>Aperçu PDF</h3><a id="q-open" hidden target="_blank" rel="noopener">Ouvrir en grand</a></div>
<p id="q-preview-status" role="status">Préparation de l’aperçu…</p>
<iframe id="q-preview" title="Aperçu de la facture personnalisée"></iframe></aside></div>
<?php endif; ?></div>
