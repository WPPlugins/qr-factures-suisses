<?php
namespace Algoria\Factures;

defined('ABSPATH') || exit;

final class FormInput
{
    /** Read only fields used by the invoice screens. Called after capability and nonce checks. */
    public static function submitted(): array
    {
        $fields = [];
        foreach (['mode','operation','model_id','draft_id','source_model','token','previous','state'] as $key) {
            if (isset($_POST[$key])) $fields[$key] = sanitize_key(wp_unslash($_POST[$key]));
        }
        foreach (['client_id','invoice_id','revision','liste','list_page'] as $key) {
            if (isset($_POST[$key])) $fields[$key] = absint(sanitize_text_field(wp_unslash($_POST[$key])));
        }
        foreach (['model_name','title','note','number','sample_number','subject','intro','query'] as $key) {
            if (isset($_POST[$key])) $fields[$key] = sanitize_text_field(wp_unslash($_POST[$key]));
        }
        foreach (['date','sample_date','number_pattern','order','default_rate','color','font','style','density',
            'logo_layout','logo_side','logo_x','logo_offset','logo_y','logo_w','new_model','remove_logo'] as $key) {
            if (isset($_POST[$key])) $fields[$key] = self::checkedValue(wp_unslash($_POST[$key]));
        }
        foreach (['client','issuer'] as $key) {
            if (!isset($_POST[$key])) continue;
            $keys = array_keys(Invoice::ADDRESS);
            if ($key === 'issuer') $keys = array_merge($keys, ['iban','prefix','vat_id']);
            $fields[$key] = self::textFields(wp_unslash($_POST[$key]), $keys);
        }
        if (isset($_POST['visible'])) {
            $values = wp_unslash($_POST['visible']);
            if (!is_array($values)) throw new \DomainException('Liste de colonnes invalide.');
            $fields['visible'] = array_values(array_filter($values, static fn($value) => in_array($value, ['qty','price'], true)));
        }
        if (isset($_POST['labels'])) $fields['labels'] = self::columnText(wp_unslash($_POST['labels']));
        if (isset($_POST['rows'])) {
            $rows = wp_unslash($_POST['rows']);
            if (!is_array($rows) || count($rows) > 60) throw new \DomainException('Ajoute entre 1 et 60 prestations.');
            $fields['rows'] = [];
            foreach ($rows as $raw) {
                $row = self::textFields($raw, ['label']);
                foreach (['qty','price','rate','included'] as $key) {
                    if (isset($raw[$key])) $row[$key] = self::checkedValue($raw[$key]);
                }
                if (isset($raw['extra'])) $row['extra'] = self::columnText($raw['extra']);
                $fields['rows'][] = $row;
            }
        }
        // Existing import add-ons receive the same JSON/base64 wire format via the hook.
        if (in_array($fields['mode'] ?? '', ['import_model','import_preview'], true)) {
            if (!empty($_POST['layout'])) $fields['layout'] = self::sanitizeLayout(wp_unslash($_POST['layout']));
            if (!empty($_POST['art'])) $fields['art'] = self::validatePng(wp_unslash($_POST['art']));
        }
        return $fields;
    }

    private static function sanitizeLayout(mixed $value): string
    {
        $layout = is_string($value) && strlen($value) <= 65536 ? json_decode($value, true, 8) : null;
        if (!is_array($layout)) throw new \DomainException('Description du modèle invalide.');
        $clean = self::layoutFields($layout, ['tableY','left','right','font','accent','headerFill','headerColor',
            'headerSize','rowSize','rowHeight','totalLabel','totalSize']);
        foreach (['columns','fields'] as $key) {
            if (!isset($layout[$key]) || !is_array($layout[$key])) throw new \DomainException('Structure du modèle invalide.');
        }
        $clean['columns'] = [];
        foreach ($layout['columns'] as $column) $clean['columns'][] = self::layoutFields($column, ['key','label','x']);
        foreach (['client','issuer','number','date','subject','intro'] as $key) {
            if (isset($layout['fields'][$key])) {
                $clean['fields'][$key] = self::layoutFields($layout['fields'][$key], ['x','y','w','size','bold','align','color','address']);
            }
        }
        return wp_json_encode($clean, JSON_THROW_ON_ERROR);
    }

    private static function layoutFields(mixed $values, array $allowed): array
    {
        if (!is_array($values)) throw new \DomainException('Champ du modèle invalide.');
        $fields = array_intersect_key($values, array_flip($allowed));
        foreach ($fields as $key => $value) {
            if (is_string($value)) $fields[$key] = sanitize_text_field($value);
            elseif (!is_scalar($value)) throw new \DomainException('Valeur du modèle invalide.');
        }
        return $fields;
    }

    private static function validatePng(mixed $value): string
    {
        $bytes = is_string($value) && strlen($value) <= 5592408 ? base64_decode($value, true) : false;
        $info = $bytes !== false && strlen($bytes) <= 4194304 ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 3200 || $info[0] * $info[1] > 6000000) {
            throw new \DomainException('Image PNG du modèle invalide.');
        }
        return base64_encode($bytes);
    }

    /** Leave domain-specific validation to Invoice, but never turn tagged input into a different amount. */
    private static function checkedValue(mixed $value): string
    {
        if (!is_string($value) || sanitize_text_field($value) !== trim($value)) {
            throw new \DomainException('Vérifie la valeur saisie dans le formulaire.');
        }
        return trim($value);
    }

    private static function textFields(mixed $values, array $keys): array
    {
        if (!is_array($values)) throw new \DomainException('Les champs du formulaire sont invalides.');
        return array_map('sanitize_text_field', array_intersect_key($values, array_flip($keys)));
    }

    private static function columnText(mixed $values): array
    {
        if (!is_array($values)) throw new \DomainException('Liste de colonnes invalide.');
        $keys = array_filter(array_keys($values), static fn($key) =>
            isset(Invoice::COLUMNS[$key]) || preg_match('/^extra_[a-z0-9]{1,16}$/D', (string)$key));
        return self::textFields($values, $keys);
    }
}
