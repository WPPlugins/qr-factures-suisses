<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;
if (isset($_GET['ajouter']) || isset($_GET['fiche'])):
    $record = [];
    if (isset($_GET['fiche'])) {
        try { $record=ClientBook::get(absint($_GET['fiche'])); }
        catch (\DomainException $e) { wp_die(esc_html($e->getMessage()),'', ['response'=>404]); }
    }
?>
<p><a href="<?php echo esc_url(url('clients')); ?>">← Carnet de clients</a></p>
<?php $form('client'); ?>
<h2><?php echo $record?'Modifier le client':'Ajouter un client'; ?></h2>
<?php if ($record): ?>
<input type="hidden" name="client_id" value="<?php echo (int)$record['id']; ?>">
<input type="hidden" name="previous" value="<?php echo esc_attr($record['fingerprint']); ?>">
<?php endif; $address('client',$record); ?>
<button class="button button-primary">Enregistrer le client</button></form>
<?php else:
    $query=sanitize_text_field(wp_unslash($_GET['recherche'] ?? ''));
    $page=min(1000000,max(1,absint($_GET['liste'] ?? 1)));
    $found=ClientBook::page($query,$page);
?>
<div class="q-title-row q-library-head"><h2>Carnet de clients</h2><a class="button button-primary" href="<?php echo esc_url(url('clients',['ajouter'=>1])); ?>">Ajouter un client</a></div>
<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="q-book-search">
<input type="hidden" name="page" value="algoria-factures"><input type="hidden" name="tab" value="clients">
<label for="q-client-search">Nom ou raison sociale</label>
<div><input id="q-client-search" type="search" name="recherche" maxlength="70" value="<?php echo esc_attr($query); ?>"><button class="button">Rechercher</button></div></form>
<?php if ($found['clients']): ?>
<div class="q-overflow"><table class="widefat striped"><thead><tr><th>Nom ou raison sociale</th><th>Adresse</th><th>Actions</th></tr></thead><tbody>
<?php foreach ($found['clients'] as $record): ?>
<tr><td><strong><?php echo esc_html($record['name']); ?></strong></td><td><?php echo esc_html(trim($record['street'].' '.$record['house'])); ?><br><?php echo esc_html($record['country'].'-'.$record['zip'].' '.$record['city']); ?></td>
<td><a href="<?php echo esc_url(url('nouvelle',['client_id'=>$record['id']])); ?>">Facturer</a> · <a href="<?php echo esc_url(url('clients',['fiche'=>$record['id']])); ?>">Modifier</a></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php else: ?><p><?php echo $query !== ''?'Aucun client ne correspond à cette recherche.':'Aucun client sur cette page.'; ?></p><?php endif; ?>
<p><?php if($page>1): ?><a href="<?php echo esc_url(url('clients',['liste'=>$page-1,'recherche'=>$query])); ?>">Page précédente</a><?php endif; ?>
<?php if ($found['more']): ?><a href="<?php echo esc_url(url('clients',['liste'=>$page+1,'recherche'=>$query])); ?>">Page suivante</a><?php endif; ?></p>
<?php endif; ?>
