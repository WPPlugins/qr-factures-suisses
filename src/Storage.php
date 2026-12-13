<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;

final class Storage
{
    public const STATES = ['draft'=>'Brouillon','sent'=>'Envoyée','paid'=>'Payée'];

    private static function models(): string
    {
        global $wpdb;
        return $wpdb->prefix.'algoria_qr_modeles';
    }

    public static function install(): void
    {
        $schema = get_option('algoria_qr_schema');
        if ($schema === '5') return;
        if ($schema === '4') { update_option('algoria_qr_schema','5',false); return; }
        self::installInvoiceTable();
        if (!in_array($schema,['2','3'],true)) self::installModelsAndNumbers();
        if ($schema !== '3') ClientBook::install();
        update_option('algoria_qr_schema','5',false);
    }

    private static function installInvoiceTable(): void
    {
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $invoices = table();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $invoices (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token varchar(36) NOT NULL,
            day date NOT NULL,
            client varchar(100) NOT NULL,
            total bigint(20) unsigned NOT NULL,
            document longtext NOT NULL,
            invoice_no varchar(80) DEFAULT NULL,
            state varchar(12) NOT NULL DEFAULT 'unknown',
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            UNIQUE KEY invoice_no (invoice_no)
        ) ENGINE=InnoDB $collation;");
        $columns=$wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM %i",$invoices));
        if (array_diff(['state','revision'],$columns)) throw new \RuntimeException('La mise à jour des factures a échoué.');
    }

    private static function installModelsAndNumbers(): void
    {
        global $wpdb;
        $models=self::models();
        $invoices=table();
        $collation=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $models (
            id varchar(36) NOT NULL,
            name varchar(80) NOT NULL,
            style text NOT NULL,
            logo longtext NOT NULL,
            PRIMARY KEY  (id)
        ) ENGINE=InnoDB $collation;");
        // The old invoices all used the year of issue and their database ID.
        $updated = $wpdb->query($wpdb->prepare("UPDATE %i SET invoice_no=CONCAT('F-',YEAR(day),'-',LPAD(id,GREATEST(5,CHAR_LENGTH(id)),'0')) WHERE invoice_no IS NULL",$invoices));
        $legacy = Invoice::modelStyle((array)get_option('algoria_qr_design', []), true);
        $logo = $legacy['logo']; unset($legacy['logo']);
        $seed = $wpdb->query($wpdb->prepare("INSERT INTO %i (id,name,style,logo) VALUES ('standard',%s,%s,%s)
            ON DUPLICATE KEY UPDATE id=id", $models, 'Modèle principal', wp_json_encode($legacy, JSON_THROW_ON_ERROR), $logo));
        if ($updated === false || $seed === false || !$wpdb->get_var($wpdb->prepare("SHOW INDEX FROM %i WHERE Key_name='invoice_no'",$invoices))) {
            throw new \RuntimeException('La mise à jour des tables de facturation a échoué.');
        }
    }

    public static function listing(): array
    {
        global $wpdb;
        $models = [];
        foreach ($wpdb->get_results($wpdb->prepare("SELECT id,name,style FROM %i ORDER BY (id='standard') DESC, name, id",self::models()), ARRAY_A) as $row) {
            $style = json_decode($row['style'],true,512,JSON_THROW_ON_ERROR);
            $models[$row['id']] = ['name'=>$row['name'], 'style'=>Invoice::modelStyle($style,$row['id']==='standard')];
        }
        return $models;
    }

    public static function model(string $id): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%s',self::models(),$id), ARRAY_A);
        if (!$row) throw new \DomainException('Modèle de facture introuvable.');
        $style = json_decode($row['style'],true,512,JSON_THROW_ON_ERROR);
        return ['id'=>$row['id'], 'name'=>$row['name'], 'style'=>Invoice::modelStyle($style+['logo'=>$row['logo']],$row['id']==='standard')];
    }

    public static function save(string $id, string $name, array $style, bool $new): void
    {
        global $wpdb;
        if ($id !== 'standard' && !wp_is_uuid($id,4)) throw new \DomainException('Identifiant de modèle invalide.');
        $logo = $style['logo']; unset($style['logo']);
        $data = ['name'=>$name, 'style'=>wp_json_encode($style, JSON_THROW_ON_ERROR), 'logo'=>$logo];
        if ($new) {
            if ($id === 'standard') throw new \DomainException('Identifiant de modèle déjà utilisé.');
            $result = $wpdb->insert(self::models(), ['id'=>$id]+$data);
            if ($result === false && self::model($id)['name'] === $name) return; // Same creation form submitted again.
        } else {
            $result = $wpdb->update(self::models(), $data, ['id'=>$id]);
        }
        if ($result === false) throw new \DomainException('Impossible d’enregistrer le modèle.');
    }

    public static function record(int $id): array
    {
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare('SELECT id,document,revision,invoice_no,state FROM %i WHERE id=%d',table(),$id),ARRAY_A);
        if (!$row) throw new \DomainException('Facture introuvable.');
        $row['document']=json_decode($row['document'],true,512,JSON_THROW_ON_ERROR);
        return $row;
    }

    public static function compose(array $input, array $issuer, ?array $original = null, bool $preview = false): array
    {
        $modelId=(string)($input['model_id'] ?? 'standard');
        if ($original && $modelId==='snapshot') {
            $model=['id'=>$original['model_id'] ?? 'standard','name'=>$original['model_name'] ?? 'Modèle principal','style'=>$original['design']];
        } else {
            $model=self::model($modelId);
        }
        $invoice=Invoice::create($input,$original['issuer'] ?? $issuer,$model['style'],$preview);
        return $invoice+['model_id'=>$model['id'],'model_name'=>$model['name']];
    }

    public static function edit(int $id, int $revision, array $input): void
    {
        global $wpdb;
        $original=self::record($id);
        $invoice=self::compose($input,[],$original['document']);
        $number=Invoice::number($invoice,$id);
        Pdf::render($invoice,$id);
        $document=wp_json_encode($invoice,JSON_THROW_ON_ERROR);
        if ($original['document']===$invoice) return;
        $result=$wpdb->update(table(),['day'=>$invoice['date'],'client'=>$invoice['client']['name'],'total'=>$invoice['total'],
            'document'=>$document,'invoice_no'=>$number,'revision'=>$revision+1],['id'=>$id,'revision'=>$revision]);
        if ($result===false) {
            if ($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE invoice_no=%s AND id<>%d',table(),$number,$id))) {
                throw new \DomainException('Ce numéro de facture est déjà utilisé. Choisis un autre numéro.');
            }
            throw new \RuntimeException('Facture non enregistrée.');
        }
        if (!$result) throw new \DomainException('La facture a été modifiée entre-temps. Rouvre-la pour retrouver la dernière version.');
    }

    public static function setState(int $id, string $previous, string $state): void
    {
        global $wpdb;
        if (!isset(self::STATES[$state])) throw new \DomainException('État de facture invalide.');
        $result=$wpdb->update(table(),['state'=>$state],['id'=>$id,'state'=>$previous]);
        if ($result===false) throw new \RuntimeException('État non enregistré.');
        if (!$result && self::record($id)['state']!==$state) {
            throw new \DomainException('L’état a changé entre-temps. Recharge la liste des factures.');
        }
    }

    public static function issue(string $token, array $input, array $issuer): int
    {
        global $wpdb;
        if (!wp_is_uuid($token,4)) throw new \DomainException('Recharge le formulaire pour créer la facture.');
        $table = table();
        $find = fn() => (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE token=%s",$table,$token));
        if ($id = $find()) return $id;
        $invoice = self::compose($input,$issuer);
        if ($wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Transaction indisponible.');
        try {
            $result = $wpdb->insert($table, ['token'=>$token,'state'=>'draft','day'=>$invoice['date'],'client'=>$invoice['client']['name'],
                'total'=>$invoice['total'],'document'=>wp_json_encode($invoice,JSON_THROW_ON_ERROR)]);
            if (!$result) throw new \RuntimeException('Insertion impossible.');
            $id = (int)$wpdb->insert_id;
            $number = Invoice::number($invoice,$id);
            Pdf::render($invoice,$id);
            if ($wpdb->update($table,['invoice_no'=>$number],['id'=>$id]) === false) {
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE invoice_no=%s",$table,$number))) {
                    throw new \DomainException('Ce numéro de facture est déjà utilisé. Choisis un autre numéro.');
                }
                throw new \RuntimeException('Numéro non enregistré.');
            }
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Émission non confirmée.');
            return $id;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            if ($existing = $find()) return $existing;
            throw $error;
        }
    }
}
