<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;

$page=max(1,absint($_GET['liste'] ?? 1)); $t=table();
$list=$wpdb->get_results($wpdb->prepare("SELECT id, day, client, total, invoice_no, state FROM %i ORDER BY id DESC LIMIT 21 OFFSET %d",$t,($page-1)*20));
if ($id=absint($_GET['issued'] ?? 0)): ?>
<div class="q-success"><strong>Facture enregistrée.</strong> <a class="button button-primary" href="<?php echo esc_url(pdfUrl($id)); ?>">Télécharger le PDF</a></div>
<?php endif; ?>
<h2>Factures enregistrées</h2>
<?php if(!$list): ?><p>Aucune facture sur cette page.</p><a class="button" href="<?php echo esc_url(url('nouvelle')); ?>">Créer une facture</a>
<?php else: ?><div class="q-overflow"><table class="widefat striped"><thead><tr><th>Aperçu</th><th>Facture</th><th>Client</th><th>Total</th><th>État</th><th>Actions</th></tr></thead><tbody>
<?php foreach(array_slice($list,0,20) as $r): $rid=(int)$r->id; ?>
<tr><td><a class="q-sheet q-saved-thumb" href="<?php echo esc_url(pdfUrl($rid,true)); ?>" data-download="<?php echo esc_url(pdfUrl($rid)); ?>" data-title="<?php echo esc_attr($r->invoice_no); ?>" aria-label="<?php echo esc_attr('Afficher la facture '.$r->invoice_no); ?>">
<canvas hidden aria-hidden="true"></canvas><span>Aperçu</span></a></td><td><strong><?php echo esc_html($r->invoice_no ?? Invoice::number(['date'=>$r->day],(int)$r->id)); ?></strong><br><?php echo esc_html(implode('.',array_reverse(explode('-',$r->day)))); ?></td><td><?php echo esc_html($r->client); ?></td><td>CHF <?php echo esc_html(Invoice::money((int)$r->total)); ?></td><td>
<form method="post" class="q-state-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
<input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('algoria_qr_manage')); ?>">
<input type="hidden" name="action" value="algoria_qr_submit"><input type="hidden" name="mode" value="invoice_state">
<input type="hidden" name="invoice_id" value="<?php echo (int) $rid; ?>"><input type="hidden" name="previous" value="<?php echo esc_attr($r->state); ?>"><input type="hidden" name="liste" value="<?php echo (int) $page; ?>">
<select name="state" required aria-label="<?php echo esc_attr('État de la facture '.$r->invoice_no); ?>">
<?php if (!isset(Storage::STATES[$r->state])): ?><option value="" selected disabled>À renseigner</option><?php endif; ?>
<?php foreach(Storage::STATES as $key=>$caption): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($r->state,$key); ?>><?php echo esc_html($caption); ?></option><?php endforeach; ?>
</select><button class="button">Appliquer</button></form></td>
<td><a href="<?php echo esc_url(url('nouvelle',['facture'=>$rid])); ?>">Modifier</a><br><a href="<?php echo esc_url(pdfUrl($rid)); ?>">Télécharger le PDF</a><br><a href="<?php echo esc_url(url('nouvelle',['reprendre'=>$r->id])); ?>">Refacturer ce client</a></td></tr>
<?php endforeach;?></tbody></table></div><?php endif; ?>
<p><?php if($page>1): ?><a href="<?php echo esc_url(url('factures',['liste'=>$page-1])); ?>">Page précédente</a><?php endif;?>
<?php if(count($list)>20): ?><a href="<?php echo esc_url(url('factures',['liste'=>$page+1])); ?>">Page suivante</a><?php endif;?></p>
<dialog class="q-invoice-dialog" aria-labelledby="q-dialog-title"><div class="q-title-row"><h2 id="q-dialog-title">Aperçu de la facture</h2><button type="button" class="button" data-close>Fermer</button></div>
<?php require __DIR__.'/invoice-reader.php'; ?>
<a data-pdf-download>Télécharger le PDF</a></dialog>
