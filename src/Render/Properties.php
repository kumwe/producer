<?php

declare(strict_types=1);

namespace Kumwe\Producer\Render;

/**
 * Bounded property and binding coercion helpers.
 *
 * Ports the reference renderer's integerProperty, stringProperty,
 * toneProperty, and stringValue helpers: every stored value is coerced into
 * a closed vocabulary or replaced by its documented fallback, never trusted.
 * Nothing here throws — a value outside its bound silently becomes the
 * fallback, which is what keeps content problems from breaking a page.
 *
 * @since   0.1.0
 */
final class Properties
{
    /**
     * Static helper set; never instantiated.
     *
     * @since   0.1.0
     */
    private function __construct()
    {
    }

    /**
     * One stored property of a node, exactly as stored.
     *
     * @param   \stdClass  $node  The decoded Blueprint node.
     * @param   string     $name  The property name.
     * @return  mixed  The stored value, or null when absent.
     * @since   0.1.0
     */
    public static function property(\stdClass $node, string $name): mixed
    {
        return $node->properties->{$name} ?? null;
    }

    /**
     * Coerce a stored value to an in-range integer, accepting a whole
     * float as the integer it denotes; anything else — out of range,
     * fractional, non-numeric — yields the fallback.
     *
     * @param   mixed  $value     The stored value.
     * @param   int    $minimum   Least accepted value, inclusive.
     * @param   int    $maximum   Greatest accepted value, inclusive.
     * @param   int    $fallback  The documented fallback.
     * @return  int  The accepted integer or the fallback.
     * @since   0.1.0
     */
    public static function integerProperty(mixed $value, int $minimum, int $maximum, int $fallback): int
    {
        if (is_int($value) && $value >= $minimum && $value <= $maximum) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value && $value >= (float) $minimum && $value <= (float) $maximum) {
            return (int) $value;
        }

        return $fallback;
    }

    /**
     * A stored string exactly as stored, or the fallback for any
     * non-string; the empty string is a valid stored value here.
     *
     * @param   mixed   $value     The stored value.
     * @param   string  $fallback  The documented fallback.
     * @return  string  The stored string or the fallback.
     * @since   0.1.0
     */
    public static function stringProperty(mixed $value, string $fallback): string
    {
        return is_string($value) ? $value : $fallback;
    }

    /**
     * A stored string admitted only when it is one of the allowed values;
     * anything else yields the fallback, never the stored bytes.
     *
     * @param   mixed         $value     The stored value.
     * @param   list<string>  $allowed   The closed vocabulary.
     * @param   string        $fallback  The documented fallback.
     * @return  string  A member of the vocabulary or the fallback.
     * @since   0.1.0
     */
    public static function enumProperty(mixed $value, array $allowed, string $fallback): string
    {
        $candidate = self::stringProperty($value, '');

        return in_array($candidate, $allowed, true) ? $candidate : $fallback;
    }

    /**
     * Accept only six-digit RGB values for renderer-owned colours.
     *
     * @param   mixed  $value  Stored colour.
     * @return  string  Exact RGB value or an empty string.
     * @since   0.11.0
     */
    public static function siteColor(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) === 1 ? $value : '';
    }

    /**
     * Compile the closed Studio siteSurface vocabulary, without a selector.
     * Cards handle padding and alignment separately so local choices win.
     *
     * @param   mixed  $surface  Host-supplied site surface.
     * @param   bool   $card     Whether this is a card.
     * @return  string  Safe CSS declarations, or an empty string.
     * @since   0.11.0
     */
    public static function surfaceDeclarations(mixed $surface, bool $card = false): string
    {
        if (!$surface instanceof \stdClass) {
            return '';
        }
        $parts = [];
        foreach (['color', 'background'] as $key) {
            $color = self::siteColor($surface->{$key} ?? null);
            if ($color !== '') {
                $parts[] = $key . ':' . $color;
            }
        }
        $padding = self::integerProperty($surface->padding ?? null, 0, 128, -1);
        if (!$card && $padding >= 0) {
            $parts[] = 'padding:' . $padding . 'px';
        }
        $radius = self::integerProperty($surface->radius ?? null, 0, 100, -1);
        if ($radius >= 0) {
            $parts[] = 'border-radius:' . $radius . 'px';
        }
        $border = self::siteColor($surface->borderColor ?? null);
        $width = self::integerProperty($surface->borderWidth ?? null, 0, 12, -1);
        $style = self::enumProperty($surface->borderStyle ?? null, ['solid', 'dashed', 'dotted'], '');
        if ($border !== '' || $width >= 0 || $style !== '') {
            $parts[] = 'border:' . ($width >= 0 ? $width : 1) . 'px ' . ($style ?: 'solid') . ' ' . ($border ?: 'currentColor');
        }
        $shadow = match ($surface->shadow ?? null) {
            'none' => 'none',
            'soft' => '0 4px 16px #0002',
            'strong' => '0 10px 32px #0005',
            default => '',
        };
        if ($shadow !== '') {
            $parts[] = 'box-shadow:' . $shadow;
        }
        $align = self::enumProperty($surface->align ?? null, ['start', 'center', 'end'], '');
        if (!$card && $align !== '') {
            $parts[] = 'text-align:' . $align;
        }
        $transform = self::enumProperty($surface->transform ?? null, ['none', 'uppercase', 'lowercase', 'capitalize'], '');
        if ($transform !== '') {
            $parts[] = 'text-transform:' . $transform;
        }
        $spacing = $surface->letterSpacing ?? null;
        if ((is_int($spacing) || is_float($spacing)) && $spacing >= -5 && $spacing <= 30) {
            $parts[] = 'letter-spacing:' . $spacing . 'px';
        }

        return implode(';', $parts);
    }

    /**
     * The closed tone vocabulary shared by toned blocks: error,
     * information, neutral, success, or warning — anything else is
     * neutral.
     *
     * @param   mixed  $value  The stored value.
     * @return  string  A member of the tone vocabulary.
     * @since   0.1.0
     */
    public static function toneProperty(mixed $value): string
    {
        return self::enumProperty($value, ['error', 'information', 'neutral', 'success', 'warning'], 'neutral');
    }

    /**
     * A stored string exactly as stored, or the empty string for any
     * non-string — the reference renderer's stringValue helper.
     *
     * @param   mixed  $value  The stored value.
     * @return  string  The stored string or ''.
     * @since   0.1.0
     */
    public static function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * The reference renderer's `stringValue(...) || fallback` idiom: an
     * ECMAScript-falsy string ('' and '0') yields the fallback, mirroring
     * the reference byte for byte.
     *
     * @param   mixed   $value     The stored value.
     * @param   string  $fallback  The documented fallback.
     * @return  string  The truthy stored string or the fallback.
     * @since   0.1.0
     */
    public static function stringValueOr(mixed $value, string $fallback): string
    {
        $string = self::stringValue($value);

        return $string === '' || $string === '0' ? $fallback : $string;
    }

    /**
     * Compile responsive styles for a trusted block renderer. The callbacks
     * read a viewport value with base fallback and test for property presence.
     * The renderer remains responsible for closing its vocabulary.
     *
     * @param   \stdClass  $node  Decoded block node.
     * @param   callable(callable(string):mixed, callable(string):bool):string  $generate
     *     Generate a complete rule for each viewport.
     * @return  string  Changed rules in increasing viewport order.
     * @since   0.10.0
     */
    public static function responsiveStyles(\stdClass $node, callable $generate): string
    {
        $properties = ($node->properties ?? null) instanceof \stdClass ? get_object_vars($node->properties) : [];
        $responsive = ($node->responsive ?? null) instanceof \stdClass ? get_object_vars($node->responsive) : [];
        $has = static fn (string $key): bool => array_key_exists($key, $properties) || array_key_exists($key, $responsive);
        $css = '';
        $previous = '';
        foreach (['compact' => 0, 'medium' => 48, 'expanded' => 75] as $view => $width) {
            $read = static function (string $key) use ($responsive, $properties, $view): mixed {
                $choices = $responsive[$key] ?? null;
                $override = $choices instanceof \stdClass ? ($choices->{$view} ?? null) : null;

                return $override ?? $properties[$key] ?? null;
            };
            $rule = $generate($read, $has);
            if ($rule !== $previous) {
                $css .= $width === 0 ? $rule : '@media (width>=' . $width . 'rem){' . $rule . '}';
            }
            if ($responsive === []) {
                break;
            }
            $previous = $rule;
        }

        return $css;
    }
}
