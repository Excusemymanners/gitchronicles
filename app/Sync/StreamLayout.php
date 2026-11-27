<?php

namespace App\Sync;

/**
 * A bundle travels as one stream of bytes: its files one after the other, in the order of the manifest.
 * The stream is cut into chunks of a fixed size (the last one may be shorter). This class does the sums that the
 * sender (what to read for chunk n) and the receiver (which chunks cover a file) share, so they cannot disagree.
 */
final class StreamLayout
{
    /**
     * Where each file starts in the stream.
     *
     * @var list<int>
     */
    private array $offsets = [];

    private int $total = 0;

    /**
     * @param  list<array{path: string, size: int, sha256: string}>  $entries
     */
    public function __construct(private readonly array $entries, private readonly int $chunkBytes)
    {
        foreach ($entries as $entry) {
            $this->offsets[] = $this->total;
            $this->total += $entry['size'];
        }
    }

    public function totalBytes(): int
    {
        return $this->total;
    }

    public function chunkCount(): int
    {
        return (int) ceil($this->total / $this->chunkBytes);
    }

    /**
     * How many bytes chunk $number has: the chunk size, or what is left for the last one.
     */
    public function chunkLength(int $number): int
    {
        return max(0, min($this->chunkBytes, $this->total - $number * $this->chunkBytes));
    }

    /**
     * Where entry $index starts in the stream.
     */
    public function offsetOf(int $index): int
    {
        return $this->offsets[$index];
    }

    /**
     * The numbers of the chunks that contain bytes of entry $index.
     *
     * @return list<int>
     */
    public function chunksCovering(int $index): array
    {
        $size = $this->entries[$index]['size'];

        if ($size === 0) {
            return [];
        }

        $first = intdiv($this->offsets[$index], $this->chunkBytes);
        $last = intdiv($this->offsets[$index] + $size - 1, $this->chunkBytes);

        return range($first, $last);
    }

    /**
     * The bytes of chunk $number, read from the files of the bundle in $directory.
     */
    public function readChunk(string $directory, int $number): string
    {
        $from = $number * $this->chunkBytes;
        $length = $this->chunkLength($number);
        $data = '';

        foreach ($this->entries as $index => $entry) {
            $start = $this->offsets[$index];
            $end = $start + $entry['size'];

            if ($end <= $from || $start >= $from + $length) {
                continue;
            }

            $handle = fopen($directory.'/'.$entry['path'], 'rb');
            fseek($handle, max(0, $from - $start));
            $data .= (string) fread($handle, min($end, $from + $length) - max($start, $from));
            fclose($handle);
        }

        return $data;
    }
}
