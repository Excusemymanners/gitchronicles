<?php

namespace App\StaticSite;

use Illuminate\Support\Facades\Process;

/**
 * A smaller copy of a video for the static site, when the original is bigger than the host accepts for one file
 * (Vercel Hobby: 100 MB). FFmpeg re-encodes it to H.264 + AAC at the bit rate that fits the size, at most 1280 px
 * wide, with the index at the start ("faststart") so the browser can play it while it downloads.
 */
class VideoWebEncoder
{
    private const AUDIO_KBPS = 96;

    private const MIN_VIDEO_KBPS = 150;

    /**
     * Write the smaller copy of $source to $target. False when FFmpeg is missing, fails, or the video is so long
     * that even a low bit rate does not fit.
     */
    public function encode(string $source, string $target, int $maxBytes): bool
    {
        $probe = Process::run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $source]);
        $seconds = (float) trim($probe->output());

        if (! $probe->successful() || $seconds <= 0) {
            return false;
        }

        // 90 % of the allowed size, spread over the duration, minus the sound.
        $videoKbps = (int) floor($maxBytes * 8 * 0.9 / $seconds / 1000) - self::AUDIO_KBPS;

        if ($videoKbps < self::MIN_VIDEO_KBPS) {
            return false;
        }

        $result = Process::timeout(3600)->run([
            'ffmpeg', '-y', '-v', 'error', '-i', $source,
            '-vf', "scale='min(1280,iw)':-2",
            ...$this->videoArguments($videoKbps),
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', self::AUDIO_KBPS.'k',
            '-movflags', '+faststart',
            $target,
        ]);

        return $result->successful() && is_file($target) && filesize($target) <= $maxBytes;
    }

    /**
     * The H.264 encoder at a fixed bit rate: libx264 when FFmpeg has it, else NVENC on an NVIDIA GPU, else
     * OpenH264 (Fedora's FFmpeg is built without libx264 but has OpenH264).
     *
     * @return list<string>
     */
    private function videoArguments(int $kbps): array
    {
        $encoders = Process::run(['ffmpeg', '-hide_banner', '-encoders'])->output();
        $rate = ['-b:v', "{$kbps}k", '-maxrate', "{$kbps}k", '-bufsize', ($kbps * 2).'k'];

        return match (true) {
            preg_match('/\slibx264\s/', $encoders) === 1 => ['-c:v', 'libx264', '-preset', 'veryfast', ...$rate],
            preg_match('/\sh264_nvenc\s/', $encoders) === 1 && file_exists('/dev/nvidiactl') => ['-c:v', 'h264_nvenc', '-preset', 'p5', '-rc', 'vbr', ...$rate],
            default => ['-c:v', 'libopenh264', '-b:v', "{$kbps}k", '-maxrate', "{$kbps}k"],
        };
    }
}
