<?php

namespace Doppar\Cynosure\Http;

use Doppar\Cynosure\Support\Settings;
use Phaseolies\Http\Response;

class PageController extends Controller
{
    public const PAGES = ['jobs', 'failed', 'workers', 'alerts'];

    private const ASSETS = [
        'app.css' => 'text/css; charset=UTF-8',
        'app.js' => 'text/javascript; charset=UTF-8',
        'inter.woff2' => 'font/woff2',
    ];

    /**
     * Show the dashboard
     *
     * @param Settings $settings
     * @return Response
     */
    public function show(Settings $settings): Response
    {
        return view('cynosure::app', [
            'base' => '/' . $settings->path(),
            'site' => (string) config('app.name', 'Doppar'),
            'canManage' => $this->access->canManage(),
            'version' => $this->version(),
        ], [
            'Cache-Control' => 'no-store, private',
            'X-Frame-Options' => 'DENY',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Send one of the files of the dashboard
     *
     * @param string $file
     * @return Response
     */
    public function asset(string $file): Response
    {
        if (!isset(self::ASSETS[$file])) {
            abort(404, 'File not found.');
        }

        return new Response((string) file_get_contents($this->path($file)), 200, [
            'Content-Type' => self::ASSETS[$file],
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Get a value that changes when the files of the dashboard change
     *
     * @return string
     */
    private function version(): string
    {
        return substr(md5(md5_file($this->path('app.css')) . md5_file($this->path('app.js'))), 0, 12);
    }

    /**
     * Get the full path of a file
     *
     * @param string $file
     * @return string
     */
    private function path(string $file): string
    {
        return dirname(__DIR__, 2) . '/resources/assets/' . $file;
    }
}
