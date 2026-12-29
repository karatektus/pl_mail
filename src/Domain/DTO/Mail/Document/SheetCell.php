<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * One spreadsheet cell, with its value already formatted the way the
 * spreadsheet showed it. Colours go through Run::colour() for the reason Run
 * gives.
 */
final readonly class SheetCell
{
    public ?string $color;
    public ?string $fill;

    /** @param ?string $align 'left', 'center', 'right' or null for the format's own */
    public function __construct(
        public string  $text,
        public bool    $numeric = false,
        public bool    $bold = false,
        public bool    $italic = false,
        ?string        $color = null,
        ?string        $fill = null,
        public ?string $align = null,
        public int     $colspan = 1,
        public int     $rowspan = 1,
        public bool    $covered = false,
    ) {
        $this->color = Run::colour($color);
        $this->fill  = Run::colour($fill);
    }

    /** A cell a merged neighbour spans over: drawn by nobody. */
    public static function covered(): self
    {
        return new self('', covered: true);
    }

    public function withSpan(int $colspan, int $rowspan): self
    {
        return new self(
            $this->text, $this->numeric, $this->bold, $this->italic, $this->color, $this->fill,
            $this->align, $colspan, $rowspan,
        );
    }

    /** The horizontal alignment to draw with: the file's, else numbers right. */
    public function alignment(): string
    {
        return $this->align ?? (true === $this->numeric ? 'right' : 'left');
    }
}
