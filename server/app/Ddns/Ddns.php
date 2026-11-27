<?php
/* 2.4.0 · DDNS — tự cập nhật bản ghi A / AAAA của tên miền node khi IP node đổi (theo cách của ProxyPanel: App\Utils\DDNS,
 * nhà cung cấp chọn trong cài đặt, một cặp Key / Secret dùng chung). Mỗi nhà cung cấp chỉ cần: liệt kê vùng (zone),
 * liệt kê / tạo / xoá bản ghi — hoặc ghi cả "bộ bản ghi" (Route 53, Azure, Google, Huawei, GoDaddy, Namecheap).
 * Đồng bộ = đưa bản ghi {tên miền, loại} về đúng danh sách IP mong muốn (thêm thiếu, xoá thừa). */

namespace App\Ddns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class Provider
{
    public const KEY = '';
    public const LABEL = '';
    /** Gợi ý ô nhập trong admin: [nhãn Key hoặc null nếu không cần, nhãn Secret] */
    public const FIELDS = ['Key', 'Secret'];
    protected const TTL = 120;

    public function __construct(protected string $key, protected string $secret) {}

    /** @return array<string,string> tên vùng => mã vùng */
    abstract protected function zones(): array;
    /** @return list<array{id:string, ip:string}> */
    protected function records(array $z, string $type): array { throw new RuntimeException('records'); }
    protected function create(array $z, string $type, string $ip): void { throw new RuntimeException('create'); }
    protected function remove(array $z, string $type, string $id): void { throw new RuntimeException('remove'); }
    /** Nhà cung cấp lưu theo bộ bản ghi: ghi đè cả danh sách (rỗng = xoá). Trả null nếu không dùng kiểu này. */
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool { return null; }

    /** Vùng chứa tên miền (khớp đuôi dài nhất) → ['zone', 'id', 'sub', 'fqdn'] */
    public function zoneFor(string $fqdn): array
    {
        $fqdn = strtolower(rtrim($fqdn, '.'));
        $zones = Cache::remember('ddns:zones:' . static::KEY . ':' . md5($this->key . $this->secret), 3600, fn() => array_change_key_case($this->zones(), CASE_LOWER));
        $best = null;
        foreach ($zones as $name => $id) {
            $name = rtrim((string)$name, '.');
            if (($fqdn === $name || str_ends_with($fqdn, '.' . $name)) && (!$best || strlen($name) > strlen($best[0]))) $best = [$name, (string)$id];
        }
        if (!$best) { Cache::forget('ddns:zones:' . static::KEY . ':' . md5($this->key . $this->secret)); throw new RuntimeException("Không thấy tên miền gốc của $fqdn trong tài khoản " . static::LABEL . '.'); }
        return ['zone' => $best[0], 'id' => $best[1], 'sub' => $fqdn === $best[0] ? '' : substr($fqdn, 0, -strlen($best[0]) - 1), 'fqdn' => $fqdn];
    }

    /** Đưa bản ghi {fqdn, type} về đúng $ips. Trả ['add' => [...], 'del' => [...]] */
    public function sync(string $fqdn, string $type, array $ips): array
    {
        $z = $this->zoneFor($fqdn);
        $ips = array_values(array_unique($ips));
        $cur = $this->records($z, $type);
        $have = array_column($cur, 'ip');
        $add = array_values(array_diff($ips, $have));
        $del = array_values(array_filter($cur, fn($r) => !in_array($r['ip'], $ips, true)));
        if (!$add && !$del) return ['add' => [], 'del' => []];
        if ($this->setAll($z, $type, $ips, $cur) === null) {
            foreach ($add as $ip) $this->create($z, $type, $ip);
            foreach ($del as $r) $this->remove($z, $type, (string)$r['id']);
        }
        return ['add' => $add, 'del' => array_column($del, 'ip')];
    }

    /** Kiểm tra Key / Secret: liệt kê vùng (không ghi gì) */
    public function test(): array { return array_keys($this->zones()); }

    protected function fail(string $what, $res): never
    {
        $msg = is_object($res) && method_exists($res, 'body') ? mb_substr(trim(strip_tags((string)$res->body())), 0, 300) : (string)$res;
        $code = is_object($res) && method_exists($res, 'status') ? ' (HTTP ' . $res->status() . ')' : '';
        throw new RuntimeException(static::LABEL . " — $what lỗi$code: " . ($msg !== '' ? $msg : 'không có phản hồi'));
    }
    protected function http() { return Http::timeout(15)->connectTimeout(8)->acceptJson(); }
    protected static function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
}

/* ---------------- REST đơn giản ---------------- */

class CloudFlare extends Provider
{
    public const KEY = 'cloudflare'; public const LABEL = 'Cloudflare';
    public const FIELDS = ['Email tài khoản (để trống nếu dùng API Token)', 'Global API Key hoặc API Token'];
    private function c() { return $this->http()->withHeaders($this->key !== '' ? ['X-Auth-Email' => $this->key, 'X-Auth-Key' => $this->secret] : ['Authorization' => 'Bearer ' . $this->secret])->baseUrl('https://api.cloudflare.com/client/v4/'); }
    private function ok($r, string $w): array { $j = $r->json(); if (!$r->successful() || empty($j['success'])) $this->fail($w, $j['errors'][0]['message'] ?? $r); return $j; }
    protected function zones(): array
    {
        $out = []; for ($p = 1; $p <= 20; $p++) { $j = $this->ok($this->c()->get('zones', ['per_page' => 50, 'page' => $p]), 'liệt kê vùng'); foreach ($j['result'] as $z) $out[$z['name']] = $z['id']; if ($p >= ($j['result_info']['total_pages'] ?? 1)) break; }
        return $out;
    }
    protected function records(array $z, string $type): array
    { return array_map(fn($r) => ['id' => $r['id'], 'ip' => $r['content']], $this->ok($this->c()->get("zones/{$z['id']}/dns_records", ['type' => $type, 'name' => $z['fqdn'], 'per_page' => 100]), 'liệt kê bản ghi')['result']); }
    protected function create(array $z, string $type, string $ip): void { $this->ok($this->c()->post("zones/{$z['id']}/dns_records", ['type' => $type, 'name' => $z['fqdn'], 'content' => $ip, 'ttl' => 60, 'proxied' => false]), 'tạo bản ghi'); }
    protected function remove(array $z, string $type, string $id): void { $this->ok($this->c()->delete("zones/{$z['id']}/dns_records/$id"), 'xoá bản ghi'); }
}

class DigitalOcean extends Provider
{
    public const KEY = 'digitalocean'; public const LABEL = 'DigitalOcean'; public const FIELDS = [null, 'Personal access token'];
    private function c() { return $this->http()->withToken($this->secret)->baseUrl('https://api.digitalocean.com/v2/'); }
    protected function zones(): array { $r = $this->c()->get('domains', ['per_page' => 200]); if (!$r->successful()) $this->fail('liệt kê tên miền', $r); return array_column($r->json('domains') ?? [], 'name', 'name'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("domains/{$z['zone']}/records", ['type' => $type, 'name' => $z['fqdn'], 'per_page' => 200]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_map(fn($x) => ['id' => (string)$x['id'], 'ip' => $x['data']], $r->json('domain_records') ?? []); }
    protected function create(array $z, string $type, string $ip): void { $r = $this->c()->post("domains/{$z['zone']}/records", ['type' => $type, 'name' => $z['sub'] ?: '@', 'data' => $ip, 'ttl' => 60]); if (!$r->successful()) $this->fail('tạo bản ghi', $r); }
    protected function remove(array $z, string $type, string $id): void { $r = $this->c()->delete("domains/{$z['zone']}/records/$id"); if (!$r->successful()) $this->fail('xoá bản ghi', $r); }
}

class Vultr extends Provider
{
    public const KEY = 'vultr'; public const LABEL = 'Vultr'; public const FIELDS = [null, 'API Key'];
    private function c() { return $this->http()->withToken($this->secret)->baseUrl('https://api.vultr.com/v2/'); }
    protected function zones(): array { $r = $this->c()->get('domains', ['per_page' => 500]); if (!$r->successful()) $this->fail('liệt kê tên miền', $r); return array_column($r->json('domains') ?? [], 'domain', 'domain'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("domains/{$z['zone']}/records", ['per_page' => 500]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_values(array_map(fn($x) => ['id' => $x['id'], 'ip' => $x['data']], array_filter($r->json('records') ?? [], fn($x) => $x['type'] === $type && strtolower($x['name']) === $z['sub']))); }
    protected function create(array $z, string $type, string $ip): void { $r = $this->c()->post("domains/{$z['zone']}/records", ['type' => $type, 'name' => $z['sub'], 'data' => $ip, 'ttl' => 120]); if (!$r->successful()) $this->fail('tạo bản ghi', $r); }
    protected function remove(array $z, string $type, string $id): void { $r = $this->c()->delete("domains/{$z['zone']}/records/$id"); if (!$r->successful()) $this->fail('xoá bản ghi', $r); }
}

class DNSimple extends Provider
{
    public const KEY = 'dnsimple'; public const LABEL = 'DNSimple'; public const FIELDS = ['Account ID', 'Access token'];
    private function c() { return $this->http()->withToken($this->secret)->baseUrl('https://api.dnsimple.com/v2/' . rawurlencode($this->key) . '/'); }
    protected function zones(): array { $r = $this->c()->get('zones', ['per_page' => 100]); if (!$r->successful()) $this->fail('liệt kê vùng', $r); return array_column($r->json('data') ?? [], 'name', 'name'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("zones/{$z['zone']}/records", ['name' => $z['sub'], 'type' => $type, 'per_page' => 100]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_map(fn($x) => ['id' => (string)$x['id'], 'ip' => $x['content']], $r->json('data') ?? []); }
    protected function create(array $z, string $type, string $ip): void { $r = $this->c()->post("zones/{$z['zone']}/records", ['name' => $z['sub'], 'type' => $type, 'content' => $ip, 'ttl' => 60]); if (!$r->successful()) $this->fail('tạo bản ghi', $r); }
    protected function remove(array $z, string $type, string $id): void { $r = $this->c()->delete("zones/{$z['zone']}/records/$id"); if (!$r->successful()) $this->fail('xoá bản ghi', $r); }
}

class Vercel extends Provider
{
    public const KEY = 'vercel'; public const LABEL = 'Vercel'; public const FIELDS = ['Team ID (để trống nếu tài khoản cá nhân)', 'Token'];
    private function c() { $c = $this->http()->withToken($this->secret)->baseUrl('https://api.vercel.com/'); return $this->key !== '' ? $c->withQueryParameters(['teamId' => $this->key]) : $c; }
    protected function zones(): array { $r = $this->c()->get('v5/domains', ['limit' => 100]); if (!$r->successful()) $this->fail('liệt kê tên miền', $r); return array_column($r->json('domains') ?? [], 'name', 'name'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("v4/domains/{$z['zone']}/records", ['limit' => 100]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_values(array_map(fn($x) => ['id' => $x['id'], 'ip' => $x['value']], array_filter($r->json('records') ?? [], fn($x) => $x['type'] === $type && strtolower($x['name']) === $z['sub']))); }
    protected function create(array $z, string $type, string $ip): void { $r = $this->c()->post("v2/domains/{$z['zone']}/records", ['name' => $z['sub'], 'type' => $type, 'value' => $ip, 'ttl' => 60]); if (!$r->successful()) $this->fail('tạo bản ghi', $r); }
    protected function remove(array $z, string $type, string $id): void { $r = $this->c()->delete("v2/domains/{$z['zone']}/records/$id"); if (!$r->successful()) $this->fail('xoá bản ghi', $r); }
}

class Porkbun extends Provider
{
    public const KEY = 'porkbun'; public const LABEL = 'Porkbun'; public const FIELDS = ['API Key', 'Secret API Key'];
    private function p(string $path, array $body = []): array
    { $r = $this->http()->asJson()->post('https://api.porkbun.com/api/json/v3/' . $path, ['apikey' => $this->key, 'secretapikey' => $this->secret] + $body);
      $j = $r->json(); if (!$r->successful() || ($j['status'] ?? '') !== 'SUCCESS') $this->fail($path, $j['message'] ?? $r); return $j; }
    protected function zones(): array { return array_column($this->p('domain/listAll')['domains'] ?? [], 'domain', 'domain'); }
    protected function records(array $z, string $type): array
    { return array_map(fn($x) => ['id' => (string)$x['id'], 'ip' => $x['content']], $this->p("dns/retrieveByNameType/{$z['zone']}/$type/{$z['sub']}")['records'] ?? []); }
    protected function create(array $z, string $type, string $ip): void { $this->p("dns/create/{$z['zone']}", ['name' => $z['sub'], 'type' => $type, 'content' => $ip, 'ttl' => '600']); }
    protected function remove(array $z, string $type, string $id): void { $this->p("dns/delete/{$z['zone']}/$id"); }
}

class Namesilo extends Provider
{
    public const KEY = 'namesilo'; public const LABEL = 'NameSilo'; public const FIELDS = [null, 'API Key'];
    private function g(string $op, array $q = []): array
    { $r = $this->http()->get('https://www.namesilo.com/api/' . $op, ['version' => 1, 'type' => 'json', 'key' => $this->secret] + $q);
      $j = $r->json('reply'); if (!$r->successful() || !in_array((string)($j['code'] ?? ''), ['300', '301', '302'], true)) $this->fail($op, $j['detail'] ?? $r); return $j; }
    protected function zones(): array { $d = $this->g('listDomains')['domains']['domain'] ?? []; $d = is_array($d) ? $d : [$d]; $d = array_map(fn($x) => is_array($x) ? ($x['domain'] ?? '') : $x, $d); return array_combine($d, $d) ?: []; }
    protected function records(array $z, string $type): array
    { $rr = $this->g('dnsListRecords', ['domain' => $z['zone']])['resource_record'] ?? []; if (isset($rr['record_id'])) $rr = [$rr];
      return array_values(array_map(fn($x) => ['id' => $x['record_id'], 'ip' => $x['value']], array_filter($rr, fn($x) => $x['type'] === $type && strtolower($x['host']) === $z['fqdn']))); }
    protected function create(array $z, string $type, string $ip): void { $this->g('dnsAddRecord', ['domain' => $z['zone'], 'rrtype' => $type, 'rrhost' => $z['sub'], 'rrvalue' => $ip, 'rrttl' => 3600]); }
    protected function remove(array $z, string $type, string $id): void { $this->g('dnsDeleteRecord', ['domain' => $z['zone'], 'rrid' => $id]); }
}

class ClouDNS extends Provider
{
    public const KEY = 'cloudns'; public const LABEL = 'ClouDNS'; public const FIELDS = ['auth-id (hoặc sub-auth-id, ghi "sub:12345")', 'auth-password'];
    private function g(string $op, array $q = []): array
    { $auth = str_starts_with($this->key, 'sub:') ? ['sub-auth-id' => substr($this->key, 4)] : ['auth-id' => $this->key];
      $r = $this->http()->get("https://api.cloudns.net/dns/$op.json", $auth + ['auth-password' => $this->secret] + $q); $j = $r->json();
      if (!$r->successful() || !is_array($j) || ($j['status'] ?? '') === 'Failed') $this->fail($op, $j['statusDescription'] ?? $r); return $j; }
    protected function zones(): array { $out = []; for ($p = 1; $p <= 20; $p++) { $j = $this->g('list-zones', ['page' => $p, 'rows-per-page' => 100]); foreach ($j as $z) if (is_array($z) && isset($z['name'])) $out[$z['name']] = $z['name']; if (count($j) < 100) break; } return $out; }
    protected function records(array $z, string $type): array
    { $j = $this->g('records', ['domain-name' => $z['zone'], 'host' => $z['sub'], 'type' => $type]);
      return array_values(array_map(fn($x) => ['id' => (string)$x['id'], 'ip' => $x['record']], array_filter($j, fn($x) => is_array($x) && isset($x['record'])))); }
    protected function create(array $z, string $type, string $ip): void { $this->g('add-record', ['domain-name' => $z['zone'], 'record-type' => $type, 'host' => $z['sub'], 'record' => $ip, 'ttl' => 300]); }
    protected function remove(array $z, string $type, string $id): void { $this->g('delete-record', ['domain-name' => $z['zone'], 'record-id' => $id]); }
}

/** GoDaddy: bản ghi theo (loại, tên) — PUT thay cả danh sách, DELETE xoá hết */
class GoDaddy extends Provider
{
    public const KEY = 'godaddy'; public const LABEL = 'GoDaddy'; public const FIELDS = ['Key', 'Secret'];
    private function c() { return $this->http()->withHeaders(['Authorization' => "sso-key {$this->key}:{$this->secret}"])->baseUrl('https://api.godaddy.com/v1/domains/'); }
    protected function zones(): array { $r = $this->c()->get('', ['statuses' => 'ACTIVE', 'limit' => 1000]); if (!$r->successful()) $this->fail('liệt kê tên miền', $r); return array_column($r->json() ?? [], 'domain', 'domain'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("{$z['zone']}/records/$type/" . ($z['sub'] ?: '@')); if ($r->status() === 404) return []; if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_map(fn($x) => ['id' => $x['data'], 'ip' => $x['data']], $r->json() ?? []); }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $path = "{$z['zone']}/records/$type/" . ($z['sub'] ?: '@');
      $r = $ips ? $this->c()->asJson()->put($path, array_map(fn($ip) => ['data' => $ip, 'ttl' => 600], $ips)) : $this->c()->delete($path);
      if (!$r->successful()) $this->fail('ghi bản ghi', $r); return true; }
}

/** Namecheap: chỉ có setHosts ghi đè TOÀN BỘ bản ghi của tên miền → đọc hết, sửa phần của node, ghi lại đủ (giữ MX / email) */
class Namecheap extends Provider
{
    public const KEY = 'namecheap'; public const LABEL = 'Namecheap'; public const FIELDS = ['Username', 'API Key (nhớ thêm IP máy chủ web vào danh sách IP cho phép)'];
    private function cmd(string $c, array $q = []): \SimpleXMLElement
    { $ip = Cache::remember('ddns:myip', 3600, fn() => trim((string)Http::timeout(8)->get('https://api.ipify.org')->body()));
      $r = Http::timeout(20)->get('https://api.namecheap.com/xml.response', ['ApiUser' => $this->key, 'ApiKey' => $this->secret, 'UserName' => $this->key, 'ClientIp' => $ip, 'Command' => $c] + $q);
      $x = @simplexml_load_string((string)$r->body()); if (!$x || (string)$x['Status'] !== 'OK') $this->fail($c, $x ? (string)($x->Errors->Error ?? '') : $r); return $x; }
    private function split(string $zone): array { $p = explode('.', $zone, 2); return ['SLD' => $p[0], 'TLD' => $p[1] ?? '']; }
    protected function zones(): array { $out = []; foreach ($this->cmd('namecheap.domains.getList', ['PageSize' => 100])->CommandResponse->DomainGetListResult->Domain ?? [] as $d) $out[(string)$d['Name']] = (string)$d['Name']; return $out; }
    private function hosts(array $z): array { $out = []; foreach ($this->cmd('namecheap.domains.dns.getHosts', $this->split($z['zone']))->CommandResponse->DomainDNSGetHostsResult->host ?? [] as $h) $out[] = ['n' => (string)$h['Name'], 't' => (string)$h['Type'], 'a' => (string)$h['Address'], 'ttl' => (string)$h['TTL'], 'mx' => (string)$h['MXPref']]; return $out; }
    protected function records(array $z, string $type): array
    { $sub = $z['sub'] ?: '@'; return array_values(array_map(fn($h) => ['id' => $h['a'], 'ip' => $h['a']], array_filter($this->hosts($z), fn($h) => strtolower($h['n']) === $sub && $h['t'] === $type))); }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $sub = $z['sub'] ?: '@'; $all = array_values(array_filter($this->hosts($z), fn($h) => !(strtolower($h['n']) === $sub && $h['t'] === $type)));
      foreach ($ips as $ip) $all[] = ['n' => $sub, 't' => $type, 'a' => $ip, 'ttl' => '60', 'mx' => ''];
      $q = $this->split($z['zone']);
      foreach ($all as $i => $h) { $k = $i + 1; $q["HostName$k"] = $h['n']; $q["RecordType$k"] = $h['t']; $q["Address$k"] = $h['a']; $q["TTL$k"] = $h['ttl'] ?: '1800'; if ($h['t'] === 'MX') $q["MXPref$k"] = $h['mx'] ?: '10'; }
      if (array_filter($all, fn($h) => $h['t'] === 'MX')) $q['EmailType'] = 'MX';
      $this->cmd('namecheap.domains.dns.setHosts', $q); return true; }
}

/* ---------------- có chữ ký ---------------- */

/** Alibaba Cloud DNS (RPC, chữ ký HMAC-SHA1) — dùng chung quốc tế & Trung Quốc */
class AliYun extends Provider
{
    public const KEY = 'aliyun'; public const LABEL = 'Alibaba Cloud | 阿里云'; public const FIELDS = ['AccessKey ID', 'AccessKey Secret'];
    private static function enc(string $s): string { return str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], rawurlencode($s)); }
    private function rpc(string $action, array $p = []): array
    { $p += ['Action' => $action, 'Format' => 'JSON', 'Version' => '2015-01-09', 'AccessKeyId' => $this->key, 'SignatureMethod' => 'HMAC-SHA1', 'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'SignatureVersion' => '1.0', 'SignatureNonce' => bin2hex(random_bytes(12))];
      ksort($p, SORT_STRING); $qs = implode('&', array_map(fn($k, $v) => self::enc($k) . '=' . self::enc((string)$v), array_keys($p), $p));
      $p['Signature'] = base64_encode(hash_hmac('sha1', 'POST&%2F&' . self::enc($qs), $this->secret . '&', true));
      $r = $this->http()->asForm()->post('https://alidns.aliyuncs.com/', $p); $j = $r->json(); if (!$r->successful()) $this->fail($action, $j['Message'] ?? $r); return $j ?? []; }
    protected function zones(): array { $out = []; for ($n = 1; $n <= 20; $n++) { $j = $this->rpc('DescribeDomains', ['PageNumber' => $n, 'PageSize' => 100]); foreach ($j['Domains']['Domain'] ?? [] as $d) $out[$d['DomainName']] = $d['DomainName']; if ($n * 100 >= ($j['TotalCount'] ?? 0)) break; } return $out; }
    protected function records(array $z, string $type): array
    { return array_map(fn($x) => ['id' => (string)$x['RecordId'], 'ip' => $x['Value']], $this->rpc('DescribeSubDomainRecords', ['SubDomain' => $z['fqdn'], 'Type' => $type, 'PageSize' => 100])['DomainRecords']['Record'] ?? []); }
    protected function create(array $z, string $type, string $ip): void { $this->rpc('AddDomainRecord', ['DomainName' => $z['zone'], 'RR' => $z['sub'] ?: '@', 'Type' => $type, 'Value' => $ip, 'TTL' => 600]); }
    protected function remove(array $z, string $type, string $id): void { $this->rpc('DeleteDomainRecord', ['RecordId' => $id]); }
}

/** Tencent Cloud DNSPod (API 3.0, chữ ký TC3-HMAC-SHA256) */
class DNSPod extends Provider
{
    public const KEY = 'dnspod'; public const LABEL = 'Tencent Cloud DNSPod | 腾讯云'; public const FIELDS = ['SecretId', 'SecretKey'];
    private function api(string $action, array $p = []): array
    { $ts = time(); $date = gmdate('Y-m-d', $ts); $body = json_encode($p ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      $canon = "POST\n/\n\ncontent-type:application/json; charset=utf-8\nhost:dnspod.tencentcloudapi.com\n\ncontent-type;host\n" . hash('sha256', $body);
      $scope = "$date/dnspod/tc3_request"; $sts = "TC3-HMAC-SHA256\n$ts\n$scope\n" . hash('sha256', $canon);
      $k = hash_hmac('sha256', 'tc3_request', hash_hmac('sha256', 'dnspod', hash_hmac('sha256', $date, 'TC3' . $this->secret, true), true), true);
      $auth = "TC3-HMAC-SHA256 Credential={$this->key}/$scope, SignedHeaders=content-type;host, Signature=" . hash_hmac('sha256', $sts, $k);
      $r = $this->http()->withHeaders(['Authorization' => $auth, 'X-TC-Action' => $action, 'X-TC-Timestamp' => (string)$ts, 'X-TC-Version' => '2021-03-23'])
          ->withBody($body, 'application/json; charset=utf-8')->post('https://dnspod.tencentcloudapi.com/');
      $j = $r->json('Response'); if (!$r->successful() || isset($j['Error'])) { if (($j['Error']['Code'] ?? '') === 'ResourceNotFound.NoDataOfRecord') return []; $this->fail($action, $j['Error']['Message'] ?? $r); } return $j; }
    protected function zones(): array { $out = []; for ($o = 0; $o < 3000; $o += 100) { $j = $this->api('DescribeDomainList', ['Offset' => $o, 'Limit' => 100]); foreach ($j['DomainList'] ?? [] as $d) $out[$d['Name']] = (string)$d['DomainId']; if (count($j['DomainList'] ?? []) < 100) break; } return $out; }
    protected function records(array $z, string $type): array
    { return array_map(fn($x) => ['id' => (string)$x['RecordId'], 'ip' => $x['Value']], $this->api('DescribeRecordList', ['Domain' => $z['zone'], 'Subdomain' => $z['sub'] ?: '@', 'RecordType' => $type, 'Limit' => 100])['RecordList'] ?? []); }
    protected function create(array $z, string $type, string $ip): void { $this->api('CreateRecord', ['Domain' => $z['zone'], 'SubDomain' => $z['sub'] ?: '@', 'RecordType' => $type, 'RecordLine' => '默认', 'Value' => $ip, 'TTL' => 600]); }
    protected function remove(array $z, string $type, string $id): void { $this->api('DeleteRecord', ['Domain' => $z['zone'], 'RecordId' => (int)$id]); }
}

/** Baidu AI Cloud DNS (chữ ký bce-auth-v1) */
class Baidu extends Provider
{
    public const KEY = 'baidu'; public const LABEL = 'Baidu AI Cloud | 百度智能云'; public const FIELDS = ['Access Key', 'Secret Key'];
    private static function enc(string $s): string { return str_replace('%7E', '~', rawurlencode($s)); }
    private function req(string $method, string $path, array $query = [], ?array $body = null)
    { $ts = gmdate('Y-m-d\TH:i:s\Z'); $prefix = "bce-auth-v1/{$this->key}/$ts/1800"; $sk = hash_hmac('sha256', $prefix, $this->secret);
      ksort($query, SORT_STRING); $cq = implode('&', array_map(fn($k, $v) => self::enc($k) . '=' . self::enc((string)$v), array_keys($query), $query));
      $canon = "$method\n" . str_replace('%2F', '/', self::enc($path)) . "\n$cq\nhost:dns.baidubce.com\nx-bce-date:" . self::enc($ts);
      $auth = "$prefix/host;x-bce-date/" . hash_hmac('sha256', $canon, $sk);
      $c = $this->http()->withHeaders(['Authorization' => $auth, 'x-bce-date' => $ts]); $url = 'https://dns.baidubce.com' . $path . ($cq !== '' ? '?' . $cq : '');
      return $body !== null ? $c->withBody(json_encode($body), 'application/json')->send($method, $url) : $c->send($method, $url); }
    protected function zones(): array { $r = $this->req('GET', '/v1/dns/zone'); if (!$r->successful()) $this->fail('liệt kê vùng', $r); return array_column($r->json('zones') ?? [], 'name', 'name'); }
    protected function records(array $z, string $type): array
    { $r = $this->req('GET', "/v1/dns/zone/{$z['zone']}/record", ['rr' => $z['sub'] ?: '@']); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      return array_values(array_map(fn($x) => ['id' => (string)$x['id'], 'ip' => $x['value']], array_filter($r->json('records') ?? [], fn($x) => $x['type'] === $type))); }
    protected function create(array $z, string $type, string $ip): void { $r = $this->req('POST', "/v1/dns/zone/{$z['zone']}/record", ['clientToken' => bin2hex(random_bytes(8))], ['rr' => $z['sub'] ?: '@', 'type' => $type, 'value' => $ip, 'ttl' => 300]); if (!$r->successful()) $this->fail('tạo bản ghi', $r); }
    protected function remove(array $z, string $type, string $id): void { $r = $this->req('DELETE', "/v1/dns/zone/{$z['zone']}/record/$id", ['clientToken' => bin2hex(random_bytes(8))]); if (!$r->successful()) $this->fail('xoá bản ghi', $r); }
}

/** Huawei Cloud DNS (chữ ký SDK-HMAC-SHA256), bộ bản ghi */
class HuaweiCloud extends Provider
{
    public const KEY = 'huaweicloud'; public const LABEL = 'Huawei Cloud | 华为云'; public const FIELDS = ['Access Key ID', 'Secret Access Key'];
    private static function enc(string $s): string { return str_replace('%7E', '~', rawurlencode($s)); }
    private function req(string $method, string $path, array $query = [], ?array $body = null)
    { $ts = gmdate('Ymd\THis\Z'); ksort($query, SORT_STRING); $cq = implode('&', array_map(fn($k, $v) => self::enc($k) . '=' . self::enc((string)$v), array_keys($query), $query));
      $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES) : '';
      $canon = "$method\n" . rtrim($path, '/') . "/\n$cq\ncontent-type:application/json\nhost:dns.myhuaweicloud.com\nx-sdk-date:$ts\n\ncontent-type;host;x-sdk-date\n" . hash('sha256', $payload);
      $auth = "SDK-HMAC-SHA256 Access={$this->key}, SignedHeaders=content-type;host;x-sdk-date, Signature=" . hash_hmac('sha256', "SDK-HMAC-SHA256\n$ts\n" . hash('sha256', $canon), $this->secret);
      $c = $this->http()->withHeaders(['Authorization' => $auth, 'X-Sdk-Date' => $ts])->withBody($payload, 'application/json');
      return $c->send($method, 'https://dns.myhuaweicloud.com' . $path . ($cq !== '' ? '?' . $cq : '')); }
    protected function zones(): array { $r = $this->req('GET', '/v2/zones', ['type' => 'public', 'limit' => 500]); if (!$r->successful()) $this->fail('liệt kê vùng', $r); return array_column($r->json('zones') ?? [], 'id', 'name'); }
    private function set(array $z, string $type): ?array
    { $r = $this->req('GET', "/v2/zones/{$z['id']}/recordsets", ['name' => $z['fqdn'] . '.', 'type' => $type]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      foreach ($r->json('recordsets') ?? [] as $s) if (rtrim(strtolower($s['name']), '.') === $z['fqdn'] && $s['type'] === $type) return $s; return null; }
    protected function records(array $z, string $type): array { $s = $this->set($z, $type); return array_map(fn($ip) => ['id' => $ip, 'ip' => $ip], $s['records'] ?? []); }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $s = $this->set($z, $type);
      $r = !$ips ? ($s ? $this->req('DELETE', "/v2/zones/{$z['id']}/recordsets/{$s['id']}") : null)
         : ($s ? $this->req('PUT', "/v2/zones/{$z['id']}/recordsets/{$s['id']}", [], ['records' => $ips, 'ttl' => 300])
               : $this->req('POST', "/v2/zones/{$z['id']}/recordsets", [], ['name' => $z['fqdn'] . '.', 'type' => $type, 'records' => $ips, 'ttl' => 300]));
      if ($r && !$r->successful()) $this->fail('ghi bản ghi', $r); return true; }
}

/** Amazon Route 53 (chữ ký AWS SigV4, XML), bộ bản ghi */
class Amazon extends Provider
{
    public const KEY = 'amazon'; public const LABEL = 'Amazon Route 53'; public const FIELDS = ['Access key ID', 'Secret access key'];
    private function req(string $method, string $path, array $query = [], string $body = '')
    { $t = time(); $amz = gmdate('Ymd\THis\Z', $t); $d = gmdate('Ymd', $t);
      ksort($query, SORT_STRING); $cq = implode('&', array_map(fn($k, $v) => rawurlencode($k) . '=' . rawurlencode((string)$v), array_keys($query), $query));
      $canon = "$method\n$path\n$cq\nhost:route53.amazonaws.com\nx-amz-date:$amz\n\nhost;x-amz-date\n" . hash('sha256', $body);
      $scope = "$d/us-east-1/route53/aws4_request";
      $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 'route53', hash_hmac('sha256', 'us-east-1', hash_hmac('sha256', $d, 'AWS4' . $this->secret, true), true), true), true);
      $auth = "AWS4-HMAC-SHA256 Credential={$this->key}/$scope, SignedHeaders=host;x-amz-date, Signature=" . hash_hmac('sha256', "AWS4-HMAC-SHA256\n$amz\n$scope\n" . hash('sha256', $canon), $k);
      $c = Http::timeout(15)->withHeaders(['Authorization' => $auth, 'X-Amz-Date' => $amz]); $url = 'https://route53.amazonaws.com' . $path . ($cq !== '' ? '?' . $cq : '');
      $r = $body !== '' ? $c->withBody($body, 'application/xml')->send($method, $url) : $c->send($method, $url);
      $x = @simplexml_load_string((string)$r->body()); if (!$r->successful() || !$x) $this->fail($path, $x ? (string)($x->Error->Message ?? '') : $r); return $x; }
    protected function zones(): array { $out = []; foreach ($this->req('GET', '/2013-04-01/hostedzone', ['maxitems' => '100'])->HostedZones->HostedZone ?? [] as $h) $out[rtrim((string)$h->Name, '.')] = basename((string)$h->Id); return $out; }
    protected function records(array $z, string $type): array
    { $out = []; $x = $this->req('GET', "/2013-04-01/hostedzone/{$z['id']}/rrset", ['name' => $z['fqdn'] . '.', 'type' => $type, 'maxitems' => '1']);
      foreach ($x->ResourceRecordSets->ResourceRecordSet ?? [] as $s) if (rtrim(strtolower((string)$s->Name), '.') === $z['fqdn'] && (string)$s->Type === $type) foreach ($s->ResourceRecords->ResourceRecord ?? [] as $rr) $out[] = ['id' => (string)$rr->Value, 'ip' => (string)$rr->Value];
      return $out; }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $act = $ips ? 'UPSERT' : 'DELETE'; $vals = $ips ?: array_column($cur, 'ip'); if (!$vals) return true;
      $rr = implode('', array_map(fn($ip) => '<ResourceRecord><Value>' . htmlspecialchars($ip) . '</Value></ResourceRecord>', $vals));
      $xml = '<?xml version="1.0" encoding="UTF-8"?><ChangeResourceRecordSetsRequest xmlns="https://route53.amazonaws.com/doc/2013-04-01/"><ChangeBatch><Changes><Change><Action>' . $act . '</Action><ResourceRecordSet><Name>' . htmlspecialchars($z['fqdn']) . '.</Name><Type>' . $type . '</Type><TTL>60</TTL><ResourceRecords>' . $rr . '</ResourceRecords></ResourceRecordSet></Change></Changes></ChangeBatch></ChangeResourceRecordSetsRequest>';
      $this->req('POST', "/2013-04-01/hostedzone/{$z['id']}/rrset/", [], $xml); return true; }
}

/** Microsoft Azure DNS (OAuth client credentials), bộ bản ghi. Key = "subscriptionId,tenantId,clientId" */
class Azure extends Provider
{
    public const KEY = 'azure'; public const LABEL = 'Microsoft Azure DNS'; public const FIELDS = ['Subscription ID,Tenant ID,Client ID (cách nhau bằng dấu phẩy)', 'Client secret (Value)'];
    private function ids(): array { $p = array_map('trim', explode(',', $this->key)); if (count($p) !== 3) throw new RuntimeException('Azure: Key phải có dạng "subscriptionId,tenantId,clientId".'); return $p; }
    private function c()
    { [, $tenant, $client] = $this->ids();
      $tok = Cache::remember('ddns:azure:' . md5($this->key . $this->secret), 3000, function () use ($tenant, $client) {
          $r = Http::timeout(15)->asForm()->post('https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token', ['grant_type' => 'client_credentials', 'client_id' => $client, 'client_secret' => $this->secret, 'scope' => 'https://management.azure.com/.default']);
          if (!$r->successful() || !$r->json('access_token')) $this->fail('lấy token', $r->json('error_description') ?? $r); return $r->json('access_token'); });
      return $this->http()->withToken($tok)->baseUrl('https://management.azure.com')->withQueryParameters(['api-version' => '2018-05-01']); }
    protected function zones(): array
    { [$sub] = $this->ids(); $r = $this->c()->get('/subscriptions/' . rawurlencode($sub) . '/providers/Microsoft.Network/dnszones'); if (!$r->successful()) $this->fail('liệt kê vùng', $r);
      return array_column($r->json('value') ?? [], 'id', 'name'); }
    private function path(array $z, string $type): string { return $z['id'] . '/' . $type . '/' . ($z['sub'] ?: '@'); }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get($this->path($z, $type)); if ($r->status() === 404) return []; if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      $k = $type === 'A' ? 'ipv4Address' : 'ipv6Address'; return array_map(fn($x) => ['id' => $x[$k], 'ip' => $x[$k]], $r->json("properties.{$type}Records") ?? []); }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $k = $type === 'A' ? 'ipv4Address' : 'ipv6Address';
      $r = $ips ? $this->c()->asJson()->put($this->path($z, $type), ['properties' => ['TTL' => 60, "{$type}Records" => array_map(fn($ip) => [$k => $ip], $ips)]]) : $this->c()->delete($this->path($z, $type));
      if (!$r->successful()) $this->fail('ghi bản ghi', $r); return true; }
}

/** Google Cloud DNS (service account JSON → JWT → OAuth token), bộ bản ghi. Secret = nội dung file JSON credentials */
class Google extends Provider
{
    public const KEY = 'google'; public const LABEL = 'Google Cloud DNS'; public const FIELDS = [null, 'Nội dung file JSON của service account'];
    private function cred(): array { $j = json_decode($this->secret, true); if (!is_array($j) || empty($j['private_key']) || empty($j['client_email']) || empty($j['project_id'])) throw new RuntimeException('Google: Secret phải là nội dung file JSON của service account.'); return $j; }
    private function c()
    { $j = $this->cred();
      $tok = Cache::remember('ddns:google:' . md5($this->secret), 3000, function () use ($j) {
          $now = time(); $h = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $j['private_key_id'] ?? '']));
          $p = self::b64url(json_encode(['iss' => $j['client_email'], 'scope' => 'https://www.googleapis.com/auth/ndev.clouddns.readwrite', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
          if (!openssl_sign("$h.$p", $sig, $j['private_key'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('Google: không ký được bằng private_key.');
          $r = Http::timeout(15)->asForm()->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$h.$p." . self::b64url($sig)]);
          if (!$r->successful() || !$r->json('access_token')) $this->fail('lấy token', $r->json('error_description') ?? $r); return $r->json('access_token'); });
      return $this->http()->withToken($tok)->baseUrl('https://dns.googleapis.com/dns/v1/projects/' . rawurlencode($j['project_id']) . '/'); }
    protected function zones(): array { $r = $this->c()->get('managedZones'); if (!$r->successful()) $this->fail('liệt kê vùng', $r); $out = []; foreach ($r->json('managedZones') ?? [] as $m) $out[rtrim($m['dnsName'], '.')] = $m['name']; return $out; }
    protected function records(array $z, string $type): array
    { $r = $this->c()->get("managedZones/{$z['id']}/rrsets", ['name' => $z['fqdn'] . '.', 'type' => $type]); if (!$r->successful()) $this->fail('liệt kê bản ghi', $r);
      $out = []; foreach ($r->json('rrsets') ?? [] as $s) foreach ($s['rrdatas'] ?? [] as $ip) $out[] = ['id' => $ip, 'ip' => $ip]; return $out; }
    protected function setAll(array $z, string $type, array $ips, array $cur): ?bool
    { $base = "managedZones/{$z['id']}/rrsets"; $one = "$base/" . rawurlencode($z['fqdn'] . '.') . "/$type";
      $r = !$ips ? $this->c()->delete($one) : ($cur ? $this->c()->asJson()->patch($one, ['rrdatas' => $ips, 'ttl' => 60]) : $this->c()->asJson()->post($base, ['name' => $z['fqdn'] . '.', 'type' => $type, 'ttl' => 60, 'rrdatas' => $ips]));
      if (!$r->successful()) $this->fail('ghi bản ghi', $r); return true; }
}

/** Danh sách nhà cung cấp + tạo theo cài đặt */
final class Ddns
{
    public const PROVIDERS = [AliYun::class, Amazon::class, Azure::class, Baidu::class, CloudFlare::class, ClouDNS::class, DigitalOcean::class, DNSimple::class, DNSPod::class, GoDaddy::class, Google::class, HuaweiCloud::class, Namecheap::class, Namesilo::class, Porkbun::class, Vercel::class, Vultr::class];
    public static function list(): array { return array_map(fn($c) => ['key' => $c::KEY, 'label' => $c::LABEL, 'fields' => $c::FIELDS], self::PROVIDERS); }
    public static function make(string $mode, string $key, string $secret): Provider
    { foreach (self::PROVIDERS as $c) if ($c::KEY === $mode) return new $c(trim($key), trim($secret)); throw new RuntimeException('Chưa chọn nhà cung cấp DNS.'); }
}
