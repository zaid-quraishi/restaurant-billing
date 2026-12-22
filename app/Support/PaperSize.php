<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The one place paper dimensions are defined. Templates consume them through CSS
 * custom properties, so adding a width touches this enum only.
 */
enum PaperSize: string
{
    case Thermal58 = 'thermal58';
    case Thermal80 = 'thermal80';
    case A4 = 'a4';

    /**
     * Printable width — narrower than the nominal roll, because thermal heads
     * do not print edge to edge. 58mm rolls print ~48mm and 80mm rolls ~72mm;
     * using the nominal width is exactly how content ends up clipped.
     */
    public function width(): string
    {
        return match ($this) {
            self::Thermal58 => '48mm',
            self::Thermal80 => '72mm',
            self::A4 => '210mm',
        };
    }

    /** Page padding. Thermal rolls get almost none; A4 needs a real margin. */
    public function padding(): string
    {
        return match ($this) {
            self::Thermal58, self::Thermal80 => '2mm',
            self::A4 => '12mm',
        };
    }

    /** Base font size. 58mm needs smaller type to fit a line of item + price. */
    public function fontSize(): string
    {
        return match ($this) {
            self::Thermal58 => '11px',
            self::Thermal80 => '13px',
            self::A4 => '14px',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Thermal58 => '58mm thermal',
            self::Thermal80 => '80mm thermal',
            self::A4 => 'A4 paper',
        };
    }

    /** Options for a Filament select. */
    public static function options(): array
    {
        return array_combine(
            array_column(self::cases(), 'value'),
            array_map(fn (self $c) => $c->label(), self::cases()),
        );
    }

    /**
     * Resolve a request-supplied override, falling back to the shop default.
     * Unknown values fall back rather than throwing — a stale bookmark or a
     * hand-edited query string must not 500 the till mid-service.
     */
    public static function resolve(?string $override, ?string $shopDefault = null): self
    {
        return self::tryFrom((string) $override)
            ?? self::tryFrom((string) $shopDefault)
            ?? self::Thermal80;
    }
}
