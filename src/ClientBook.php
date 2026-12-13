<?php
namespace Algoria\Factures;
defined('ABSPATH') || exit;

final class ClientBook
{
    public const PAGE_SIZE = 20;

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix.'algoria_qr_clients';
    }

    public static function install(): void
    {
        global $wpdb;
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(70) NOT NULL,
            street varchar(70) NOT NULL,
            house varchar(16) NOT NULL,
            zip varchar(16) NOT NULL,
            city varchar(35) NOT NULL,
            country char(2) NOT NULL,
            fingerprint char(64) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY fingerprint (fingerprint),
            KEY name (name)
        ) ENGINE=InnoDB $collation;");
        if (!$wpdb->get_var($wpdb->prepare("SHOW INDEX FROM %i WHERE Key_name='fingerprint'",$table))) {
            throw new \RuntimeException('La création du carnet de clients a échoué.');
        }
    }

    public static function page(string $query, int $page): array
    {
        global $wpdb;
        $table = self::table();
        $needle = '%'.$wpdb->esc_like(mb_substr(trim($query),0,70)).'%';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,name,street,house,zip,city,country,fingerprint FROM %i
            WHERE name LIKE %s ORDER BY name,city,street,house,id LIMIT %d OFFSET %d",
            $table, $needle, self::PAGE_SIZE + 1, (max(1,$page)-1)*self::PAGE_SIZE), ARRAY_A);
        if ($wpdb->last_error) throw new \RuntimeException('Le carnet de clients est indisponible.');
        return ['clients'=>array_slice($rows,0,self::PAGE_SIZE),'more'=>count($rows)>self::PAGE_SIZE];
    }

    public static function get(int $id): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',self::table(),$id), ARRAY_A);
        if (!$row) throw new \DomainException('Client introuvable dans le carnet.');
        return $row;
    }

    public static function save(array $input, int $id = 0, string $previous = ''): array
    {
        global $wpdb;
        $table = self::table();
        $address = Invoice::address($input);
        $parts = array_map(static fn($value) => mb_strtolower(preg_replace('/\s+/u',' ',trim($value))),$address);
        $fingerprint = hash('sha256',wp_json_encode(array_values($parts),JSON_THROW_ON_ERROR));
        if (!$id) {
            // An identical address submitted twice is one entry. Namesakes have separate addresses.
            $result = $wpdb->query($wpdb->prepare("INSERT INTO %i (name,street,house,zip,city,country,fingerprint)
                VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
                $table,$address['name'],$address['street'],$address['house'],$address['zip'],$address['city'],$address['country'],$fingerprint));
            $id=(int)$wpdb->insert_id;
        } else {
            $result = $wpdb->update($table,$address+['fingerprint'=>$fingerprint],['id'=>$id,'fingerprint'=>$previous]);
            if ($result === 0 && self::get($id)['fingerprint'] !== $fingerprint) {
                throw new \DomainException('Cette fiche a été modifiée. Rouvre-la avant de réessayer.');
            }
        }
        if ($result === false) throw new \DomainException('Enregistrement impossible. Vérifie si cette adresse existe déjà dans le carnet.');
        return self::get($id);
    }
}
