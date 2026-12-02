<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;
use Zara\Studio\Browsing\ValueRenderer;

final class StudioFieldSpecFactory
{
    public function __construct(private readonly ValueRenderer $renderer)
    {
    }

    /**
     * @param array<string, mixed> $rawValues column => engine value
     * @return list<array<string, mixed>>
     */
    public function fieldSpecs(TableInfo $info, array $rawValues, bool $creating): array
    {
        $specs = [];
        foreach ($info->columns as $column) {
            $isKey = in_array($column->name, $info->primaryKey, true);
            $value = $column->isBinary() ? '' : $this->renderer->formValue($rawValues[$column->name] ?? null, $column);
            $choices = $column->allowedValues();
            $selectedChoices = $column->multipleChoice ? $this->selectedChoices($column, $value) : [];
            $storedSetIsValid = !$column->multipleChoice
                || ($choices !== [] && $selectedChoices !== null);
            // A stored value outside the declared labels — data that predates the
            // enum, or a type the inspector misread — has to survive the form
            // untouched: a select that cannot show it would silently write the
            // first label over the real value.
            if (!$column->multipleChoice && $choices !== [] && $value !== '' && !in_array($value, $choices, true)) {
                $choices = [];
            }
            $frozen = $column->autoIncrement || $column->isBinary() || (!$creating && $isKey)
                || !$storedSetIsValid;

            $frozenReason = null;
            if ($column->autoIncrement) {
                $frozenReason = 'filled by the engine';
            } elseif ($column->isBinary()) {
                $frozenReason = 'binary content never round-trips through a form';
            } elseif (!$storedSetIsValid) {
                $frozenReason = 'the stored value cannot be safely matched to the declared choices';
            } elseif ($frozen) {
                $frozenReason = 'primary key';
            }
            $multiline = !$frozen && ($column->isMultiline() || str_contains($value, "\n"));
            $control = $frozen || $multiline || $choices !== [] || $column->logicalType === LogicalType::Bool
                ? null
                : $this->textControl($column, $value);

            $specs[] = [
                'name' => $column->name,
                'type' => $column->typeLabel(),
                'required' => $creating && !$column->nullable && !$column->autoIncrement && $column->defaultValue === null,
                'nullable' => $column->nullable,
                'hasDefault' => $column->defaultValue !== null,
                'value' => $control === null ? $value : $control['value'],
                'frozen' => $frozen,
                'frozenReason' => $frozenReason,
                'multiline' => $multiline,
                'rows' => $multiline ? $this->textRows($value) : 0,
                'boolean' => $column->logicalType === LogicalType::Bool,
                'booleanValue' => match (true) {
                    $value === '' => '',
                    $value === 'true' || $value === '1' => 'true',
                    default => 'false',
                },
                'choices' => $choices,
                'choiceOptions' => array_map(
                    static fn(string $choice): array => [
                        'value' => $choice,
                        'selected' => in_array($choice, $selectedChoices ?? [], true),
                    ],
                    $choices,
                ),
                'multipleChoice' => $column->multipleChoice,
                'inputType' => $control['type'] ?? 'text',
                'step' => $control['step'] ?? '',
                'placeholder' => $control['placeholder'] ?? '',
                'length' => $column->length,
            ];
        }

        return $specs;
    }

    /**
     * The narrowest HTML control that can display this value without losing it.
     * A native date or number field renders a value it cannot represent as
     * empty, and an empty submit writes NULL over real data — so the rich
     * control is used only when the stored value round-trips, and anything the
     * engine kept in an unusual shape stays a text field.
     *
     * @return array{type: string, step: string, placeholder: string, value: string}
     */
    private function textControl(ColumnInfo $column, string $value): array
    {
        $fallback = ['type' => 'text', 'step' => '', 'placeholder' => '', 'value' => $value];

        return match ($column->logicalType) {
            LogicalType::Int => $this->numberControl($value, '1', true),
            // A text control preserves every digit beyond JavaScript's safe integer range.
            LogicalType::BigInt => ['type' => 'text', 'step' => '', 'placeholder' => '', 'value' => $value],
            LogicalType::Decimal => $this->numberControl($value, $this->decimalStep($column)),
            LogicalType::Float => $this->numberControl($value, 'any'),
            LogicalType::Date => $this->dateControl($value, $fallback),
            LogicalType::DateTime => $this->dateTimeControl($value, $fallback),
            LogicalType::Time => $this->timeControl($value, $fallback),
            default => $fallback,
        };
    }

    /**
     * @return array{type: string, step: string, placeholder: string, value: string}
     */
    private function numberControl(string $value, string $step, bool $integer = false): array
    {
        $pattern = $integer
            ? '/^-?(0|[1-9]\d*)$/'
            : '/^-?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/';
        if ($value !== '' && preg_match($pattern, $value) !== 1) {
            return ['type' => 'text', 'step' => '', 'placeholder' => '', 'value' => $value];
        }

        return ['type' => 'number', 'step' => $step, 'placeholder' => '', 'value' => $value];
    }

    /**
     * @param array{type: string, step: string, placeholder: string, value: string} $fallback
     * @return array{type: string, step: string, placeholder: string, value: string}
     */
    private function dateControl(string $value, array $fallback): array
    {
        $fallback['placeholder'] = 'YYYY-MM-DD';

        if ($value === '' || (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            return ['type' => 'date', 'step' => '', 'placeholder' => '', 'value' => $value];
        }

        return $fallback;
    }

    /**
     * @param array{type: string, step: string, placeholder: string, value: string} $fallback
     * @return array{type: string, step: string, placeholder: string, value: string}
     */
    private function dateTimeControl(string $value, array $fallback): array
    {
        $fallback['placeholder'] = 'YYYY-MM-DD HH:MM:SS';

        if ($value === '') {
            return ['type' => 'datetime-local', 'step' => '1', 'placeholder' => '', 'value' => ''];
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) ([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            // Fractional seconds, a zero date, an engine-specific suffix: none
            // of them fit the control, all of them stay editable as text.
            return $fallback;
        }

        return [
            'type' => 'datetime-local',
            'step' => '1',
            'placeholder' => '',
            'value' => sprintf('%s-%s-%sT%s:%s:%s', $parts[1], $parts[2], $parts[3], $parts[4], $parts[5], $parts[6] ?? '00'),
        ];
    }

    /**
     * @param array{type: string, step: string, placeholder: string, value: string} $fallback
     * @return array{type: string, step: string, placeholder: string, value: string}
     */
    private function timeControl(string $value, array $fallback): array
    {
        $fallback['placeholder'] = 'HH:MM:SS';

        if ($value === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $value) === 1) {
            return ['type' => 'time', 'step' => '1', 'placeholder' => '', 'value' => $value];
        }

        // MySQL TIME is a duration too: "838:59:59" and "-1:02:03" are valid
        // values a clock control cannot show.
        return $fallback;
    }

    private function decimalStep(ColumnInfo $column): string
    {
        $scale = $column->scale;

        return match (true) {
            $scale === null || $scale < 1 => '1',
            $scale > 6 => 'any',
            default => number_format(10 ** -$scale, $scale, '.', ''),
        };
    }

    /** Textarea lines that show the value without scrolling it away. */
    private function textRows(string $value): int
    {
        $lines = max(substr_count($value, "\n") + 1, (int) ceil(strlen($value) / 90));

        return max(5, min(18, $lines));
    }

    /**
     * @return list<string>
     */
    private function selectedChoices(ColumnInfo $column, string $value): ?array
    {
        if ($value === '') {
            return [];
        }

        if ($column->multipleChoiceJson) {
            try {
                $selected = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
        } else {
            $selected = explode(',', $value);
        }

        if (!is_array($selected) || !array_is_list($selected)) {
            return null;
        }

        foreach ($selected as $choice) {
            if (!is_string($choice) || !in_array($choice, $column->allowedValues(), true)) {
                return null;
            }
        }
        if (count(array_unique($selected)) !== count($selected)) {
            return null;
        }

        return $selected;
    }
}
