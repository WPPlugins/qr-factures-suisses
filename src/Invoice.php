<?php
declare(strict_types=1);

namespace Algoria\Factures;

use DomainException;
use Sprain\SwissQrBill\DataGroup\Element\{AdditionalInformation, CreditorInformation, PaymentAmountInformation, PaymentReference, StructuredAddress};
use Sprain\SwissQrBill\QrBill;
use Sprain\SwissQrBill\Reference\QrPaymentReferenceGenerator;

final class Invoice
{
    public const COLUMNS = ['label' => 'Prestation', 'qty' => 'Quantité', 'price' => 'Prix unitaire', 'amount' => 'Montant'];
    public const MAX_EXTRA_COLUMNS = 6;
    public const NUMBER_PATTERN = 'F-{AAAA}-{N}';
    public const ADDRESS = ['name' => 'Nom ou raison sociale', 'street' => 'Rue', 'house' => 'N°', 'zip' => 'NPA', 'city' => 'Localité', 'country' => 'Pays (code ISO)'];

    public static function text(mixed $value, int $max, string $field, bool $required = true): string
    {
        $value = is_string($value) ? trim($value) : '';
        if (($required && $value === '') || mb_strlen($value) > $max || preg_match('/<[a-z!?\/]|[\x00-\x1f\x7f]/iu', $value)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text validation message. The HTML controller escapes it at output.
            throw new DomainException("Vérifie le champ « $field » (maximum $max caractères).");
        }
        if (mb_convert_encoding(mb_convert_encoding($value, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') !== $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text validation message. The HTML controller escapes it at output.
            throw new DomainException("Le champ « $field » contient un caractère que la police PDF ne peut pas imprimer.");
        }
        return $value;
    }

    public static function address(array $data): array
    {
        $limits = ['name'=>70, 'street'=>70, 'house'=>16, 'zip'=>16, 'city'=>35, 'country'=>2];
        $address = [];
        foreach (self::ADDRESS as $key => $label) {
            $address[$key] = self::text($data[$key] ?? '', $limits[$key], $label, $key !== 'house');
        }
        foreach ($address as &$part) {
            $part = strtr($part, ['’'=>"'","‘"=>"'","–"=>'-',"—"=>'-',' '=>' ','“'=>'"','”'=>'"']);
            if (preg_match('/[^'.\Sprain\SwissQrBill\QrCode\QrCode::SUPPORTED_CHARACTERS.']/u', $part)) {
                throw new DomainException('L’adresse contient un caractère non admis dans le QR de paiement.');
            }
        }
        unset($part);
        $address['country'] = strtoupper($address['country']);
        if (!self::structured($address)->isValid()) {
            throw new DomainException('Vérifie l’adresse et le code pays à deux lettres.');
        }
        return $address;
    }

    public static function structured(array $a): StructuredAddress
    {
        return StructuredAddress::createWithStreet($a['name'], $a['street'], $a['house'], $a['zip'], $a['city'], $a['country']);
    }

    public static function issuer(array $data): array
    {
        $address = self::address($data);
        $iban = strtoupper(preg_replace('/\s+/', '', self::text($data['iban'] ?? '', 40, 'IBAN')));
        if (!CreditorInformation::create($iban)->isValid()) {
            throw new DomainException('L’IBAN de l’entreprise doit être un IBAN suisse ou liechtensteinois valide.');
        }
        $prefix = self::text($data['prefix'] ?? '', 11, 'Préfixe bancaire', false);
        if ($prefix !== '' && !ctype_digit($prefix)) {
            throw new DomainException('Le préfixe bancaire doit contenir uniquement des chiffres.');
        }
        return $address + ['iban'=>$iban, 'prefix'=>$prefix, 'vat_id'=>self::text($data['vat_id'] ?? '', 32, 'N° TVA', false)];
    }

    private const DEFAULT_RATE = '8.1';

    public static function defaults(): array
    {
        return ['color'=>'#24544c', 'font'=>'Helvetica', 'style'=>'bandes', 'density'=>'normal', 'logo_x'=>0,
            'logo_layout'=>'above', 'logo_side'=>'left', 'logo_offset'=>0, 'default_rate'=>self::DEFAULT_RATE, 'number_pattern'=>self::NUMBER_PATTERN, 'logo_y'=>0, 'logo_w'=>42, 'title'=>'Facture', 'note'=>'', 'columns'=>array_keys(self::COLUMNS),
            'labels'=>self::COLUMNS, 'order'=>array_keys(self::COLUMNS), 'logo'=>''];
    }

    // Upgrade editable models only. Issued invoices use the geometry in their snapshot.
    public static function modelStyle(array $stored, bool $principal): array
    {
        $s = array_replace(self::defaults(), $stored);
        if (isset($stored['logo_side'])) return $s;
        if ($principal && $s['default_rate'] === '0') $s['default_rate'] = self::DEFAULT_RATE;
        $s['logo_side'] = $s['logo_x'] < 50 ? 'left' : 'right';
        if ($s['logo'] !== '') {
            [$w, $h] = getimagesizefromstring(base64_decode($s['logo']));
            $scale = min($s['logo_w'] / $w, 22 / $h);
            $s['logo_w'] = max(8, (int)round(max($w, $h) * $scale));
            if ($s['logo_layout'] === 'inline') {
                $fraction = $s['logo_x'] / 100 - ($s['logo_side'] === 'right' ? 1 : 0);
                $s['logo_offset'] = (int)round((180 - $w * $scale) * $fraction);
            }
        }
        return $s;
    }

    public static function design(array $input, string $logo): array
    {
        $s = self::defaults();
        foreach (['logo_layout'=>['above','inline'], 'logo_side'=>['left','right'], 'style'=>['bandes','lignes','grille'], 'density'=>['compact','normal','aere'], 'font'=>['Helvetica','Times','Courier']] as $key=>$values) {
            if (in_array($input[$key] ?? null, $values, true)) $s[$key] = $input[$key];
        }
        if (preg_match('/^#[\da-f]{6}$/iD', (string)($input['color'] ?? ''))) $s['color'] = $input['color'];
        foreach (['logo_x'=>[0,100], 'logo_offset'=>[-90,90], 'logo_y'=>[0,18], 'logo_w'=>[8,75]] as $key=>[$min,$max]) {
            $s[$key] = max($min, min($max, (int)($input[$key] ?? $s[$key])));
        }
        $s['title'] = self::text($input['title'] ?? 'Facture', 38, 'Titre');
        $s['note'] = self::text($input['note'] ?? '', 160, 'Mention de bas de facture', false);
        $s['default_rate'] = self::quantity(self::decimal($input['default_rate'] ?? $s['default_rate'], 10000, 'TVA par défaut'));
        $pattern = self::text($input['number_pattern'] ?? self::NUMBER_PATTERN, 36, 'Format du numéro');
        if (substr_count($pattern, '{N}') !== 1 || preg_match('/[^A-Za-z0-9 ._\/-]/', str_replace(['{AAAA}','{N}'], '', $pattern))) {
            throw new DomainException('Le format du numéro doit contenir {N}. Tu peux ajouter {AAAA}, du texte, des tirets ou des barres obliques.');
        }
        $s['number_pattern'] = $pattern;
        $order = explode(',', self::text($input['order'] ?? 'label,qty,price,amount', 220, 'Colonnes'));
        if (count($order) > 4 + self::MAX_EXTRA_COLUMNS || count($order) !== count(array_unique($order)) || array_diff(array_keys(self::COLUMNS), $order)) {
            throw new DomainException('Vérifie la liste des colonnes du modèle.');
        }
        $visible = (array)($input['visible'] ?? ['qty','price']);
        $s['order'] = $order;
        $s['columns'] = [];
        foreach ($order as $key) {
            $custom = !isset(self::COLUMNS[$key]);
            if ($custom && !preg_match('/^extra_[a-z0-9]{1,16}$/D', $key)) throw new DomainException('Colonne personnalisée invalide.');
            $s['labels'][$key] = self::text($input['labels'][$key] ?? (self::COLUMNS[$key] ?? ''), 24, 'Intitulé de colonne');
            if ($custom || in_array($key, ['label','amount'], true) || in_array($key, $visible, true)) $s['columns'][] = $key;
        }
        $s['logo'] = $logo;
        return $s;
    }

    private static function decimal(mixed $value, int $max, string $field, bool $signed = false): int
    {
        $v = trim(str_replace(',', '.', is_scalar($value) ? (string)$value : ''));
        $negative = $signed && (str_starts_with($v, '-') || str_starts_with($v, '−'));
        if ($negative) $v = mb_substr($v, 1);
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $v, $m)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text validation message. The HTML controller escapes it at output.
            throw new DomainException("Vérifie « $field ». Saisis un montant avec au plus deux décimales.");
        }
        $n = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
        if ($n > $max) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text validation message. The HTML controller escapes it at output.
            throw new DomainException("« $field » est trop élevé.");
        }
        return $negative ? -$n : $n;
    }

    public static function create(array $input, array $issuer, array $design, bool $preview = false): array
    {
        if ($preview) {
            $issuer += array_fill_keys(array_keys(self::ADDRESS),'') + ['vat_id'=>''];
            if (!$issuer['name']) $issuer['name']='Mon entreprise';
        }
        if (!$issuer) throw new DomainException('Enregistre d’abord les coordonnées de ton entreprise.');
        $date = self::text($input['date'] ?? '', 10, 'Date', !$preview);
        $parts = explode('-', $date);
        if ((!$preview || $date !== '') && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]))) {
            throw new DomainException('La date de facture est invalide.');
        }
        $number = self::text($input['number'] ?? '', 48, 'Numéro de facture', false);
        if (preg_match('/[^'.\Sprain\SwissQrBill\QrCode\QrCode::SUPPORTED_CHARACTERS.']/u', $number)) {
            throw new DomainException('Le numéro contient un caractère non imprimable dans le QR de paiement.');
        }
        $raw = $input['rows'] ?? [];
        if (!is_array($raw) || !$raw || count($raw) > 60) throw new DomainException('Ajoute entre 1 et 60 prestations.');
        $rows = []; $net = 0; $taxes = [];
        foreach ($raw as $r) {
            if (!is_array($r)) throw new DomainException('Prestation invalide.');
            if ($preview) {
                foreach (['label'=>'Prestation','qty'=>'1','price'=>'0','rate'=>$design['default_rate'] ?? self::DEFAULT_RATE] as $field=>$fallback) {
                    if (($r[$field] ?? '') === '') $r[$field]=$fallback;
                }
            }
            $label = self::text($r['label'] ?? '', 190, 'Prestation');
            $qty = self::decimal($r['qty'] ?? '', 9999999, 'Quantité');
            $price = self::decimal($r['price'] ?? '', 999999999, 'Prix unitaire', true);
            $rate = self::decimal($r['rate'] ?? $design['default_rate'] ?? self::DEFAULT_RATE, 10000, 'TVA');
            if ($qty === 0) throw new DomainException('La quantité doit être supérieure à zéro.');
            // Round the absolute value first: a deduction exactly reverses the same charge.
            $sign = $price < 0 ? -1 : 1;
            $amount = $sign * intdiv($qty * abs($price) + 50, 100);
            if (abs($amount) > 99999999999) throw new DomainException('Le montant dépasse le maximum de la QR-facture.');
            $included = ($r['included'] ?? '') === '1';
            $divisor = $included ? 10000 + $rate : 10000;
            $tax = $sign * intdiv(abs($amount) * $rate + intdiv($divisor,2), $divisor);
            $net += $included ? $amount - $tax : $amount;
            if ($rate) $taxes[$rate] = ($taxes[$rate] ?? 0) + $tax;
            $extra = [];
            foreach (array_diff($design['columns'], array_keys(self::COLUMNS)) as $key) {
                $extra[$key] = self::text($r['extra'][$key] ?? '', 100, $design['labels'][$key], false);
            }
            $rows[] = compact('label','qty','price','rate','amount','extra','included');
        }
        $total = $net + array_sum($taxes);
        if ((!$preview && $total <= 0) || $total > 99999999999) throw new DomainException('Le total doit être compris entre CHF 0.01 et CHF 999 999 999.99.');
        $clientInput = (array)($input['client'] ?? []);
        if ($preview) {
            $client = [];
            foreach (self::ADDRESS as $key=>$caption) $client[$key]=self::text($clientInput[$key] ?? '',70,$caption,false);
            if ($client['name']==='') $client['name']='Nom du client';
        } else {
            $client = self::address($clientInput);
        }
        ksort($taxes);
        $document = compact('date','number','issuer','client','design','rows','net','taxes','total');
        foreach (['subject'=>100,'intro'=>220] as $key=>$limit) {
            if (isset($design['imported']['fields'][$key])) $document[$key]=self::text($input[$key] ?? '',$limit,'Texte de l’en-tête', false);
        }
        return $document;
    }

    public static function number(array $invoice, int $id): string
    {
        if (($invoice['number'] ?? '') !== '') return $invoice['number'];
        return strtr($invoice['design']['number_pattern'] ?? self::NUMBER_PATTERN, [
            '{AAAA}'=>substr($invoice['date'], 0, 4), '{N}'=>sprintf('%05d', $id)
        ]);
    }

    public static function bill(array $invoice, int $id): QrBill
    {
        $issuer = $invoice['issuer'];
        $account = CreditorInformation::create($issuer['iban']);
        $reference = $account->containsQrIban()
            ? PaymentReference::create('QRR', QrPaymentReferenceGenerator::generate($issuer['prefix'] ?: null, (string)$id))
            : PaymentReference::create('NON');
        $bill = QrBill::create()->setCreditor(self::structured($issuer))->setUltimateDebtor(self::structured($invoice['client']))
            ->setCreditorInformation($account)->setPaymentReference($reference)
            ->setPaymentAmountInformation(PaymentAmountInformation::create('CHF', $invoice['total']/100))
            ->setAdditionalInformation(AdditionalInformation::create('Facture '.self::number($invoice, $id)));
        if (!$bill->isValid()) throw new DomainException('La section de paiement est invalide. Vérifie les noms, les adresses et les coordonnées bancaires.');
        return $bill;
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', ' ');
    }

    public static function quantity(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');
    }

    public static function sample(array $design, array $metadata = []): array
    {
        $issuer = self::issuer(['name'=>'Atelier du Léman (exemple)', 'street'=>'Rue du Lac','house'=>'12','zip'=>'1000','city'=>'Lausanne','country'=>'CH','iban'=>'CH9300762011623852957']);
        $client = ['name'=>'Camille Morel (exemple)','street'=>'Rue du Marché','house'=>'4','zip'=>'1800','city'=>'Vevey','country'=>'CH'];
        $extra = [];
        foreach (array_diff($design['columns'], array_keys(self::COLUMNS)) as $key) $extra[$key] = 'Exemple';
        return self::create(['client'=>$client,'subject'=>'Prestations de peinture','intro'=>'Travaux prévus selon le devis accepté.','date'=>$metadata['date'] ?? (function_exists('wp_date') ? wp_date('Y-m-d') : gmdate('Y-m-d')),'number'=>$metadata['number'] ?? '', 'rows'=>[
            ['label'=>'Conception graphique','qty'=>'2.5','price'=>'120','extra'=>$extra],
            ['label'=>'Préparation des fichiers','qty'=>'1','price'=>'75','extra'=>$extra]
        ]], $issuer, $design);
    }
}
