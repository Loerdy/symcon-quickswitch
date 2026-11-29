<?php

declare(strict_types=1);

// Bedienelemente für Variablen im Pfeil-Menü (Zusatzvariablen bei QuickSwitch, Einstellungen bei QuickDevice).
// Setzt den Trait QuickSwitchPresentation sowie Translate() und SendDebug() der Modulklasse voraus.
trait QuickSwitchControls
{
    /**
     * Bedienelement nach Variablentyp und Darstellung: Boolean => Umschalter, Aufzählung (auch String) => Buttons,
     * String ohne Aufzählung => Textfeld, Schieberegler bzw. Profil mit Wertebereich => Schieberegler,
     * Farbe (RGB-Integer) => Farbtupfer und Farbton-Regler.
     * Andere Variablen werden nicht unterstützt.
     */
    private function extraControl(int $variableId): ?array
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId) || !HasAction($variableId)) {
            return null;
        }
        $type = IPS_GetVariable($variableId)['VariableType'];
        if ($type === VARIABLETYPE_BOOLEAN) {
            return ['type' => 'toggle'];
        }
        $presets = $this->colorPresets($variableId);
        if ($presets !== null) {
            // Farbtupfer, wenn die Farb-Darstellung keine Standardwerte hat
            return ['type' => 'color', 'presets' => $presets !== [] ? $presets : ['#FF3B30', '#FF9500', '#FFCC00', '#34C759', '#00BCD4', '#007AFF', '#AF52DE', '#E91E63']];
        }
        $options = $this->enumerationOptions($variableId);
        if ($options !== []) {
            return ['type' => 'buttons', 'options' => $options];
        }
        if ($type === VARIABLETYPE_STRING) {
            return ['type' => 'text'];
        }
        $range = $this->sliderRange($variableId);
        return $range !== null ? ['type' => 'slider'] + $range : null;
    }

    // Auswahlwert, der dem Wert entspricht: Texte exakt, Zahlen mit Rundungstoleranz.
    private function matchingOption(array $control, mixed $value): ?array
    {
        foreach ($control['options'] ?? [] as $option) {
            if (is_string($option['value'])
                ? $option['value'] === $value
                : (is_int($value) || is_float($value)) && abs($option['value'] - $value) < 1e-9) {
                return $option;
            }
        }
        return null;
    }

    // Prüft einen Wert aus der Kachel gegen das Bedienelement und wandelt ihn in den Variablentyp; null = ungültig.
    private function extraValue(array $control, int $variableId, mixed $value): bool|int|float|string|null
    {
        $type = IPS_GetVariable($variableId)['VariableType'];
        switch ($control['type']) {
            case 'toggle':
                return is_bool($value) ? $value : null;

            case 'text':
                // Obergrenze für Texte aus dem Textfeld des Pfeil-Menüs
                return is_string($value) && strlen($value) <= 1024 ? $value : null;

            case 'buttons':
                $option = $this->matchingOption($control, $value);
                if ($option === null) {
                    return null;
                }
                return match ($type) {
                    VARIABLETYPE_INTEGER => (int) round($option['value']),
                    VARIABLETYPE_FLOAT   => (float) $option['value'],
                    default              => (string) $option['value']
                };

            case 'color':
                return is_int($value) && $value >= 0 && $value <= 0xFFFFFF ? $value : null;

            case 'slider':
                if (!is_int($value) && !is_float($value)) {
                    return null;
                }
                $value = max($control['min'], min($control['max'], (float) $value));
                return $type === VARIABLETYPE_INTEGER ? (int) round($value) : $value;
        }
        return null;
    }

    // Veränderlicher Teil einer Zusatzvariable: Verfügbarkeit, Wert und formatierter Wert.
    private function extraState(int $variableId, ?array $control): array
    {
        if ($control === null) {
            return ['id' => $variableId, 'available' => false, 'value' => null, 'text' => ''];
        }
        $value = GetValue($variableId);
        try {
            $text = trim((string) GetValueFormatted($variableId));
        } catch (Throwable $e) {
            $text = '';
        }
        // Ohne passende Darstellung liefert Symcon nur den Rohwert; dann eigener Text. Ein Wert, der in keiner
        // Auswahl vorkommt (z. B. -1 = keine Aktion), bleibt leer.
        $raw = is_bool($value) ? ['0', '1', 'true', 'false'] : [(string) $value];
        if ($control['type'] === 'color') {
            // Farben immer als #RRGGBB; Werte außerhalb von RGB (z. B. -1 = keine Farbe) bleiben leer.
            $text = $this->hexColor($value);
        } elseif ($text === '' || $text === '-' || in_array($text, $raw, true)) {
            $text = match ($control['type']) {
                'toggle'  => $this->Translate($value ? 'On' : 'Off'),
                'slider'  => $control['prefix'] . number_format((float) $value, $control['digits'], ',', '') . $control['suffix'],
                'buttons' => $this->matchingOption($control, $value)['caption'] ?? '',
                default   => (string) $value
            };
        }
        return ['id' => $variableId, 'available' => true, 'value' => $value, 'text' => $text];
    }
}
