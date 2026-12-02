<?php

namespace App\Support;

/**
 * What kind of file something is, from its MIME type and name. Drives how a preview is made
 * (Thumbnailer) and how the viewer shows it. Mirrored for the browser in resources/js/lib/filekind.ts.
 */
class FileKind
{
    /** Photos browsers show natively. */
    public const WEB_IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico'];

    /** Photos only ImageMagick can read: phone, print and camera formats. */
    public const OTHER_IMAGE = ['heic', 'heif', 'tif', 'tiff', 'psd', 'dng', 'cr2', 'cr3', 'nef', 'arw', 'orf', 'rw2', 'raf', 'srw', 'pef', 'jxl'];

    /** Video and audio browsers usually play. Others still get a poster/length but no player. */
    public const WEB_VIDEO = ['mp4', 'm4v', 'webm', 'mov', 'ogv'];

    public const OTHER_VIDEO = ['mkv', 'avi', 'wmv', 'flv', 'mpg', 'mpeg', '3gp', 'mts', 'm2ts'];

    public const WEB_AUDIO = ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'oga', 'opus', 'flac'];

    public const OTHER_AUDIO = ['wma', 'aiff', 'aif', 'amr'];

    /** Zip-based documents that may carry their own preview picture inside. */
    public const OFFICE = ['docx', 'xlsx', 'pptx', 'docm', 'xlsm', 'pptm', 'odt', 'ods', 'odp', 'pages', 'numbers', 'key', 'doc', 'xls', 'ppt', 'rtf'];

    public const TEXT = ['txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'yml', 'yaml', 'log', 'ini', 'toml', 'env', 'sql', 'html', 'htm', 'css', 'scss',
        'js', 'mjs', 'ts', 'tsx', 'jsx', 'php', 'py', 'rb', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'hpp', 'cs', 'sh', 'bash', 'zsh', 'ps1', 'bat', 'vue', 'svelte', 'srt', 'vtt'];

    public const ARCHIVE = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'zst', 'dmg', 'iso'];

    public const FONT = ['ttf', 'otf', 'woff', 'woff2'];

    public static function ext(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * image · photo (needs a server preview) · svg · pdf · video · audio · office · text · archive · font · other
     */
    public static function of(?string $mime, string $name): string
    {
        $ext = self::ext($name);
        $mime = strtolower((string) $mime);

        return match (true) {
            $ext === 'svg' || $mime === 'image/svg+xml' => 'svg',
            in_array($ext, self::WEB_IMAGE, true) => 'image',
            in_array($ext, self::OTHER_IMAGE, true) || in_array($mime, ['image/heic', 'image/heif', 'image/tiff', 'image/vnd.adobe.photoshop'], true) => 'photo',
            str_starts_with($mime, 'image/') => 'image',
            $ext === 'pdf' || $mime === 'application/pdf' => 'pdf',
            in_array($ext, self::WEB_VIDEO, true) || in_array($ext, self::OTHER_VIDEO, true) || str_starts_with($mime, 'video/') => 'video',
            in_array($ext, self::WEB_AUDIO, true) || in_array($ext, self::OTHER_AUDIO, true) || str_starts_with($mime, 'audio/') => 'audio',
            in_array($ext, self::OFFICE, true) => 'office',
            in_array($ext, self::TEXT, true) || str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml'], true) => 'text',
            in_array($ext, self::ARCHIVE, true) => 'archive',
            in_array($ext, self::FONT, true) => 'font',
            default => 'other',
        };
    }

    /** Can a browser play this video/audio without help? (Others get Download.) */
    public static function playable(string $kind, string $name): bool
    {
        $ext = self::ext($name);

        return ($kind === 'video' && in_array($ext, self::WEB_VIDEO, true))
            || ($kind === 'audio' && in_array($ext, self::WEB_AUDIO, true));
    }

    /**
     * The Content-Type to send when the viewer opens the original inline, or null when it must
     * download instead. Text of any kind (including HTML and SVG source) is sent as plain text so
     * it can never run as a page.
     */
    public static function inlineType(string $kind, ?string $mime, string $name): ?string
    {
        $ext = self::ext($name);

        return match ($kind) {
            'image' => $mime && str_starts_with($mime, 'image/') ? $mime : 'image/'.($ext === 'jpg' ? 'jpeg' : $ext),
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            'video', 'audio' => self::playable($kind, $name) ? ($mime && preg_match('#^(video|audio)/#', $mime) ? $mime : null) ?? self::avType($kind, $ext) : null,
            'text' => 'text/plain; charset=utf-8',
            default => null,
        };
    }

    private static function avType(string $kind, string $ext): string
    {
        return [
            'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'ogv' => 'video/ogg',
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
            'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'flac' => 'audio/flac',
        ][$ext] ?? $kind.'/'.$ext;
    }
}
