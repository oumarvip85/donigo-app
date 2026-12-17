<?php

namespace App\Support;

/** Applications Android publiées sur le site (public/telechargement), avec taille et empreinte SHA-256. */
class Downloads
{
    public const APPS = [
        'sender' => ['file' => 'donigo-expediteur.apk', 'name' => 'DoniGo Expéditeur'],
        'courier' => ['file' => 'donigo-livreur.apk', 'name' => 'DoniGo Livreur'],
        'company' => ['file' => 'donigo-entreprise.apk', 'name' => 'DoniGo Entreprise'],
    ];

    /** @return array{url:string,size_mb:string,sha256:?string,updated:string}|null */
    public static function android(string $key, bool $arm32 = false): ?array
    {
        $a = self::APPS[$key] ?? null;
        if ($a && $arm32) {
            $a['file'] = self::file32($a['file']);
        }
        $f = $a ? public_path('telechargement/'.$a['file']) : null;
        if (! $f || ! is_file($f)) {
            return null;
        }
        $sums = public_path('telechargement/SHA256SUMS');
        $sha = null;
        if (is_file($sums) && preg_match('/^([a-f0-9]{64})\s+\*?'.preg_quote($a['file'], '/').'$/m', (string) file_get_contents($sums), $m)) {
            $sha = $m[1];
        }

        return ['file' => $a['file'], 'url' => '/telechargement/'.$a['file'], 'size_mb' => number_format(filesize($f) / 1048576, 1, ',', ' '), 'sha256' => $sha,
            'updated' => date('d/m/Y', filemtime($f))];
    }

    /** Variante pour anciens téléphones Android 32 bits (l'APK principal est en 64 bits). */
    public static function file32(string $file): string
    {
        return preg_replace('/\.apk$/', '-32bits.apk', $file);
    }
}
