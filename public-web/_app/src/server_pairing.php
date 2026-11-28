<?php
declare(strict_types=1);
if (!defined('ZODEE_INTERNAL') && PHP_SAPI !== 'cli') { http_response_code(404); exit; }

trait ServerPairingService {
    public function createServerPin(array $input): array {
        $this->limit();
        $account = $this->requireAccount()['id'];
        fields($input, ['server', 'name', 'mode']);
        $server = $input['server'] ?? '';
        if (!is_string($server)) fail(400, 'Invalid server ID.');
        return transaction(function () use ($input, $account, $server) {
            query('SELECT id FROM accounts WHERE id=? FOR UPDATE', [$account]);
            if ($server !== '') {
                $owned = query('SELECT k.name,o.requested_mode FROM server_keys k JOIN server_owners o ON o.server_id=k.id WHERE k.id=? AND o.account_id=?', [$server,$account])->fetch();
                if (!$owned) fail(404, 'Server not found in your account.');
                $name = $owned['name'];
                $mode = $owned['requested_mode'];
            } else {
                $name = clean_text($input['name'] ?? null, 80);
                $mode = $input['mode'] ?? 'normal';
                if (!in_array($mode, ['normal','conquest','hybrid'], true)) fail(400, 'Invalid hosting preference.');
            }
            query('DELETE FROM server_pairing_pins WHERE expires_at<=UTC_TIMESTAMP(6)');
            if ($server !== '') query('DELETE FROM server_pairing_pins WHERE server_id=? AND account_id=?', [$server,$account]);
            if (query('SELECT COUNT(*) FROM server_pairing_pins WHERE account_id=?', [$account])->fetchColumn() >= 8) {
                fail(429, 'Too many active setup PINs.');
            }
            $pin = strtoupper(bin2hex(random_bytes(5)));
            query('INSERT INTO server_pairing_pins(pin_hash,account_id,server_id,server_name,requested_mode,expires_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE)',
                [token_hash($pin),$account,$server === '' ? null : $server,$name,$mode]);
            return ['pin'=>$pin,'name'=>$name,'server'=>$server];
        });
    }

    public function redeemServerPin(array $input): array {
        $this->limit();
        fields($input, ['pin','server']);
        $pin = is_string($input['pin'] ?? null) ? strtoupper(trim($input['pin'])) : '';
        $expected = $input['server'] ?? '';
        if (!preg_match('/\A[A-F0-9]{10}\z/', $pin) || !is_string($expected) ||
            ($expected !== '' && !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $expected))) {
            fail(400, 'Invalid setup PIN or server ID.');
        }
        $hash = token_hash($pin);
        return transaction(function () use ($hash, $expected) {
            $account = query('SELECT account_id FROM server_pairing_pins WHERE pin_hash=? AND expires_at>UTC_TIMESTAMP(6)', [$hash])->fetchColumn();
            if (!$account) fail(401, 'Setup PIN expired or already used.');
            query('SELECT id FROM accounts WHERE id=? FOR UPDATE', [$account]);
            $pin = query('SELECT * FROM server_pairing_pins WHERE pin_hash=? AND expires_at>UTC_TIMESTAMP(6) FOR UPDATE', [$hash])->fetch();
            if (!$pin) fail(401, 'Setup PIN expired or already used.');
            $id = $pin['server_id'];
            if ($expected !== '' && $expected !== $id) fail(409, 'This PIN belongs to a different server.');
            $key = random_token();
            $expires = gmdate('Y-m-d H:i:s', time()+90*86400);
            if ($id === null) {
                if (query('SELECT COUNT(*) FROM server_owners WHERE account_id=?', [$account])->fetchColumn() >= 32) {
                    fail(429, 'Account server limit reached.');
                }
                $uuid = random_bytes(16);
                $uuid[6] = chr((ord($uuid[6]) & 15) | 64);
                $uuid[8] = chr((ord($uuid[8]) & 63) | 128);
                $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($uuid), 4));
                query('INSERT INTO server_keys(id,name,key_hash,enabled,credential_expires_at) VALUES(?,?,?,0,?)',
                    [$id,$pin['server_name'],token_hash($key),$expires]);
                query('INSERT INTO server_owners(server_id,account_id,requested_mode) VALUES(?,?,?)',
                    [$id,$account,$pin['requested_mode']]);
            } else {
                query('SELECT id FROM server_keys WHERE id=? FOR UPDATE', [$id]);
                $owner = query('SELECT account_id FROM server_owners WHERE server_id=? FOR UPDATE', [$id])->fetchColumn();
                if ($owner !== $account) fail(403, 'Only the server owner can re-pair it.');
                query('UPDATE server_keys SET key_hash=?,credential_expires_at=? WHERE id=?', [token_hash($key),$expires,$id]);
                query('UPDATE server_owners SET host_revoked=0 WHERE server_id=?', [$id]);
                foreach (['servers','join_tickets','native_connections','connection_grants','server_auth_requests'] as $table) {
                    $column = $table === 'servers' ? 'id' : 'server_id';
                    query("DELETE FROM $table WHERE $column=?", [$id]);
                }
            }
            query('DELETE FROM server_pairing_pins WHERE pin_hash=?', [$hash]);
            query('INSERT INTO moderation_log(actor,action,target) VALUES(?,?,?)', [$account,'pair-host',$id]);
            return ['server'=>$id,'key'=>$key,'name'=>$pin['server_name'],'expires_at'=>str_replace(' ','T',$expires).'Z'];
        });
    }
}
