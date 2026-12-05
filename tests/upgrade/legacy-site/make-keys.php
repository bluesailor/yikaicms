<?php
/**
 * One-off keys for the isolated upgrade, written into <dir> (a fresh temporary directory owned by run.js):
 *   sign-private.pem / sign-public.b64   test package-signing key pair (the site's LICENSE_PUBKEY_B64, the endpoint's private key)
 *   ca.pem                               test CA that the disposable sites trust for TLS (curl.cainfo / openssl.cafile)
 *   update.key / update.crt              certificate for update.yikaicms.com and down.yikai.cn signed by that CA (served by update-proxy.js)
 * Nothing here is a production key; the directory is removed with the run.
 *
 *   php make-keys.php <dir>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$dir = (string) ($argv[1] ?? '');
if ($dir === '' || !is_dir($dir) || glob($dir . '/*')) throw new RuntimeException('empty directory required');
$base = (string) getenv('OPENSSL_CONF');
$cnf = $dir . '/openssl.cnf';
file_put_contents($cnf, <<<CNF
[ req ]
distinguished_name = dn
prompt = no
[ dn ]
CN = placeholder
[ v3_ca ]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[ v3_leaf ]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:update.yikaicms.com, DNS:down.yikai.cn
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid
CNF);
$opts = static fn(array $extra = []): array => ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $extra;
$key = static function () use ($opts) {
    $k = openssl_pkey_new($opts());
    if ($k === false) throw new RuntimeException('openssl_pkey_new: ' . openssl_error_string() . ' (OPENSSL_CONF=' . getenv('OPENSSL_CONF') . ')');
    return $k;
};
$export = static function ($k, string $file) use ($opts): void {
    if (!openssl_pkey_export($k, $pem, null, $opts())) throw new RuntimeException('export failed');
    file_put_contents($file, $pem);
};

// Package-signing pair (same shape as the rehearsals: PEM private key, base64 DER public key without armour)
$sign = $key();
$export($sign, $dir . '/sign-private.pem');
file_put_contents($dir . '/sign-public.b64', preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($sign)['key']));

// TLS: CA, then one leaf for update.yikaicms.com and down.yikai.cn (the language-pack index)
$caKey = $key();
$caCsr = openssl_csr_new(['commonName' => 'YikaiCMS upgrade-regression test CA (disposable)'], $caKey, $opts());
$ca = openssl_csr_sign($caCsr, null, $caKey, 30, $opts(['x509_extensions' => 'v3_ca']), random_int(1000, PHP_INT_MAX));
if ($ca === false) throw new RuntimeException('CA sign failed: ' . openssl_error_string());
openssl_x509_export($ca, $caPem);
file_put_contents($dir . '/ca.pem', $caPem);
$leafKey = $key();
$export($leafKey, $dir . '/update.key');
$leafCsr = openssl_csr_new(['commonName' => 'update.yikaicms.com'], $leafKey, $opts());
$leaf = openssl_csr_sign($leafCsr, $ca, $caKey, 30, $opts(['x509_extensions' => 'v3_leaf']), random_int(1000, PHP_INT_MAX));
if ($leaf === false) throw new RuntimeException('leaf sign failed: ' . openssl_error_string());
openssl_x509_export($leaf, $leafPem);
file_put_contents($dir . '/update.crt', $leafPem);
echo json_encode(['ok' => true, 'base_openssl_conf' => $base !== '', 'files' => array_map('basename', glob($dir . '/*') ?: [])]), "\n";
