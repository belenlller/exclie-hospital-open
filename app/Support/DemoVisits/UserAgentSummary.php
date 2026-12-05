<?php

namespace App\Support\DemoVisits;

/**
 * Resumen legible del user-agent (navegador, sistema, dispositivo) con expresiones simples,
 * sin librerías: al panel le basta «Chrome · Windows · Computadora», y la cadena completa
 * no se guarda.
 */
class UserAgentSummary
{
    /**
     * Robots, vistas previas de mensajería (WhatsApp/Telegram al pegar el enlace), clientes
     * de línea de comandos, navegadores sin ventana y las sondas de Google Cloud (health
     * checks, Cloud Scheduler, uptime checks).
     */
    private const BOT = '/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|telegram|discord|slack|linkedin|embedly|skype|curl|wget|python|go-http|httpclient|okhttp|java\/|libwww|node-fetch|axios|postman|insomnia|headless|lighthouse|pingdom|uptime|monitor|googlehc|google-cloud|googleother|google-inspectiontool|stackdriver|kube-probe|scanner|feedfetcher/i';

    public static function isBot(?string $ua): bool
    {
        $ua = trim((string) $ua);

        // Todo navegador real se anuncia como «Mozilla/5.0 …».
        return $ua === '' || ! str_starts_with($ua, 'Mozilla/') || preg_match(self::BOT, $ua) === 1;
    }

    /** @return array{browser: string, os: string, device: string} */
    public static function summarize(?string $ua): array
    {
        $ua = (string) $ua;

        return [
            'browser' => self::browser($ua),
            'os' => self::os($ua),
            'device' => self::device($ua),
        ];
    }

    private static function browser(string $ua): string
    {
        // El orden importa: Edge, Opera y Samsung también dicen «Chrome»; Chrome también dice «Safari».
        return match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgiOS') || str_contains($ua, 'EdgA/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Otro',
        };
    }

    private static function os(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iPod') => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS X') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Otro',
        };
    }

    private static function device(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPad') || str_contains($ua, 'Tablet')
                || (str_contains($ua, 'Android') && ! str_contains($ua, 'Mobile')) => 'Tableta',
            str_contains($ua, 'Mobi') || str_contains($ua, 'iPhone') || str_contains($ua, 'Android') => 'Celular',
            default => 'Computadora',
        };
    }
}
