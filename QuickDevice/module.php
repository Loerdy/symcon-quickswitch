<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/QuickSwitchMediaImage.php';
require_once __DIR__ . '/../libs/QuickSwitchPresentation.php';
require_once __DIR__ . '/../libs/QuickSwitchControls.php';

class QuickDevice extends IPSModule
{
    use QuickSwitchMediaImage;
    use QuickSwitchPresentation;
    use QuickSwitchControls;

    private const VARIABLE_MESSAGES = [VM_UPDATE, VM_DELETE];
    private const MEDIA_MESSAGES = [MM_UPDATE, MM_CHANGEFILE, MM_DELETE];
    private const DEFAULT_ICON = 'play';
    private const STATUS_INVALID_DEVICE = 201;
    private const STATUS_INVALID_LIST = 202;
    private const STATUS_INVALID_SETTING = 203;
    private const STATUS_INVALID_ALERT = 204;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Devices', '[]');
        $this->RegisterPropertyString('Settings', '[]');
        $this->RegisterPropertyString('Alerts', '[]');
        $this->RegisterPropertyBoolean('ShowStatus', true);
        $this->RegisterPropertyInteger('ReturnCategory', 0);

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        // HTML-SDK mit Vollbild (seit 9.1): Das Pfeil-Menü mit vielen Einstellungen ist in kleinen Kacheln sonst sehr eng.
        $this->SetVisualizationType(INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN);

        // Verknüpfte Variablen und Medien erst prüfen, wenn der Kernel bereit ist; sonst übernimmt das IPS_KERNELSTARTED.
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $devices = $this->readDevices();
        $this->registerObjectMessages($devices ?? [], $this->readSettings() ?? [], $this->readAlerts() ?? []);
        $this->SetStatus($this->configurationStatus($devices));
        $this->updateVisualization();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;

            case VM_UPDATE:
                // Nur Zustände übertragen; Bilder bleiben in der Kachel unverändert.
                $this->updateStates();
                break;

            case VM_DELETE:
                $this->SetStatus($this->configurationStatus($this->readDevices()));
                $this->updateVisualization();
                break;

            default:
                if (in_array($Message, self::MEDIA_MESSAGES, true)) {
                    $this->updateVisualization();
                }
                break;
        }
    }

    public function GetVisualizationTile(): string
    {
        $template = @file_get_contents(__DIR__ . '/module.html');
        if (!is_string($template)) {
            $this->SendDebug('Visualization', 'HTML-Vorlage konnte nicht geladen werden', 0);
            $this->LogMessage($this->Translate('The tile template could not be loaded.'), KL_ERROR);
            return '';
        }

        try {
            $initialState = json_encode(
                $this->buildFullState(),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            );
        } catch (Throwable $e) {
            $this->SendDebug('Visualization', 'Initialzustand konnte nicht erstellt werden: ' . $e->getMessage(), 0);
            $initialState = '{"type":"full","showStatus":false,"entries":[]}';
        }

        return str_replace('__QUICKDEVICE_INITIAL_STATE__', $initialState, $template);
    }

    // Formular aus form.json; in den Listen Einstellungen und Meldungen ist das Gerät eine Auswahl der eingetragenen Geräte.
    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) @file_get_contents(__DIR__ . '/form.json'), true);
        if (!is_array($form)) {
            $this->SendDebug('Form', 'form.json konnte nicht gelesen werden', 0);
            return '{}';
        }

        $options = [];
        foreach ($this->readDevices() ?? [] as $device) {
            $id = $device['actionVariableId'];
            if ($id <= 0 || isset($options[$id])) {
                continue;
            }
            $label = $device['label'] !== '' ? $device['label'] : $this->defaultLabel($id);
            $name = IPS_VariableExists($id) ? IPS_GetName($id) : $this->Translate('missing');
            $options[$id] = ['caption' => sprintf('%s (%s, #%d)', $label, $name, $id), 'value' => $id];
        }
        // Bereits gespeicherte Zuordnungen zu nicht (mehr) eingetragenen Geräten sichtbar halten statt sie zu verstecken.
        foreach (array_merge($this->readSettings() ?? [], $this->readAlerts() ?? []) as $item) {
            $id = $item['deviceVariableId'];
            if (!isset($options[$id])) {
                $options[$id] = ['caption' => sprintf($this->Translate('Not in the device list (#%d)'), $id), 'value' => $id];
            }
        }
        $first = array_key_first($options);

        foreach ($form['elements'] as &$element) {
            foreach ($element['items'] ?? [] as $index => $item) {
                if (($item['type'] ?? '') !== 'List' || !in_array($item['name'] ?? '', ['Settings', 'Alerts'], true)) {
                    continue;
                }
                foreach ($item['columns'] as &$column) {
                    if ($column['name'] === 'deviceVariable') {
                        $column['add'] = $first ?? 0;
                        $column['edit'] = ['type' => 'Select', 'options' => array_values($options)];
                    }
                }
                unset($column);
                $element['items'][$index] = $item;
            }
        }
        unset($element);

        return (string) json_encode($form);
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Run':
                $this->runCommand((string) $Value);
                break;

            case 'Setting':
                $this->setSetting((string) $Value);
                break;

            case 'Diagnose':
                // VORÜBERGEHEND: Diagnose des Rücksprungs aus der maximierten Kachel; nur Debug-Ausgabe.
                $this->SendDebug('Diagnose', substr((string) $Value, 0, 1000), 0);
                break;

            default:
                throw new Exception(sprintf($this->Translate('Unknown action: %s'), $Ident));
        }
    }

    // --------- Konfiguration ---------

    /**
     * @return array<int, array{actionVariableId: int, actionValue: string, label: string, showLabel: bool, icon: string, image: int, confirm: bool, statusVariableId: int, reachableVariableId: int}>|null null bei unlesbarer Liste
     */
    private function readDevices(): ?array
    {
        $rows = json_decode($this->ReadPropertyString('Devices'), true);
        if (!is_array($rows)) {
            $this->SendDebug('Devices', 'Liste der Geräte ist kein gültiges JSON', 0);
            return null;
        }

        $devices = [];
        foreach (array_values($rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $icon = is_string($row['icon'] ?? null) ? trim($row['icon']) : '';
            $devices[] = [
                'actionVariableId'    => is_int($row['actionVariable'] ?? null) ? $row['actionVariable'] : 0,
                'actionValue'         => is_string($row['actionValue'] ?? null) ? trim($row['actionValue']) : '',
                'label'               => is_string($row['label'] ?? null) ? trim($row['label']) : '',
                'showLabel'           => ($row['showLabel'] ?? true) !== false,
                'icon'                => preg_match('/^[a-z0-9-]+$/', $icon) === 1 ? $icon : '',
                'image'               => is_int($row['image'] ?? null) ? $row['image'] : 0,
                'confirm'             => ($row['confirm'] ?? false) === true,
                'statusVariableId'    => $this->optionalVariable($row['statusVariable'] ?? null),
                'reachableVariableId' => $this->optionalVariable($row['reachableVariable'] ?? null)
            ];
        }
        return $devices;
    }

    /**
     * @return array<int, array{deviceVariableId: int, variableId: int, label: string}>|null null bei unlesbarer Liste
     */
    private function readSettings(): ?array
    {
        $rows = json_decode($this->ReadPropertyString('Settings'), true);
        if (!is_array($rows)) {
            $this->SendDebug('Settings', 'Liste der Einstellungen ist kein gültiges JSON', 0);
            return null;
        }

        $settings = [];
        foreach (array_values($rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $settings[] = [
                'deviceVariableId' => is_int($row['deviceVariable'] ?? null) ? $row['deviceVariable'] : 0,
                'variableId'       => is_int($row['variable'] ?? null) ? $row['variable'] : 0,
                'label'            => is_string($row['label'] ?? null) ? trim($row['label']) : ''
            ];
        }
        return $settings;
    }

    /**
     * @return array<int, array{deviceVariableId: int, variableId: int, label: string, invert: bool}>|null null bei unlesbarer Liste
     */
    private function readAlerts(): ?array
    {
        $rows = json_decode($this->ReadPropertyString('Alerts'), true);
        if (!is_array($rows)) {
            $this->SendDebug('Alerts', 'Liste der Meldungen ist kein gültiges JSON', 0);
            return null;
        }

        $alerts = [];
        foreach (array_values($rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $alerts[] = [
                'deviceVariableId' => is_int($row['deviceVariable'] ?? null) ? $row['deviceVariable'] : 0,
                'variableId'       => is_int($row['variable'] ?? null) ? $row['variable'] : 0,
                'label'            => is_string($row['label'] ?? null) ? trim($row['label']) : '',
                'invert'           => ($row['invert'] ?? false) === true
            ];
        }
        return $alerts;
    }

    // Optionale Variable: Welcher Wert bei „Kein(e)“ gespeichert wird, ist nicht dokumentiert (Standardwert des
    // Formularelements ist 1). Jede ID ohne vorhandene Variable gilt daher als nicht ausgewählt (wie bei den Bildern).
    private function optionalVariable(mixed $value): int
    {
        return is_int($value) && $value > 0 && IPS_VariableExists($value) ? $value : 0;
    }

    private function isBooleanVariable(int $variableId): bool
    {
        return $variableId > 0
            && IPS_VariableExists($variableId)
            && IPS_GetVariable($variableId)['VariableType'] === VARIABLETYPE_BOOLEAN;
    }

    // Grund, aus dem ein Gerät ungültig ist; leer = gültig.
    private function deviceProblem(array $device): string
    {
        $actionId = $device['actionVariableId'];
        if ($actionId <= 0 || !IPS_VariableExists($actionId)) {
            return 'Aktionsvariable ' . $actionId . ' existiert nicht';
        }
        if (!HasAction($actionId)) {
            return 'Aktionsvariable ' . $actionId . ' hat keine Aktion';
        }
        if ($this->deviceCommands($device) === []) {
            return $device['actionValue'] !== ''
                ? 'Wert "' . $device['actionValue'] . '" passt nicht zum Typ der Aktionsvariable ' . $actionId
                : 'Aktionsvariable ' . $actionId . ' hat keine Aufzählung und es ist kein Wert eingetragen';
        }
        if ($device['reachableVariableId'] > 0 && !$this->isBooleanVariable($device['reachableVariableId'])) {
            return 'Erreichbarkeitsvariable ' . $device['reachableVariableId'] . ' ist nicht Boolean';
        }
        return '';
    }

    private function isValidDevice(array $device): bool
    {
        return $this->deviceProblem($device) === '';
    }

    // Bedienbar: gültig und, falls eine Erreichbarkeitsvariable verknüpft ist, erreichbar.
    private function isAvailable(array $device): bool
    {
        return $this->isValidDevice($device)
            && ($device['reachableVariableId'] === 0 || GetValueBoolean($device['reachableVariableId']));
    }

    private function configurationStatus(?array $devices): int
    {
        if ($devices === null) {
            return self::STATUS_INVALID_LIST;
        }
        if ($devices === []) {
            return IS_INACTIVE;
        }
        foreach ($devices as $device) {
            $problem = $this->deviceProblem($device);
            if ($problem !== '') {
                $this->SendDebug('Devices', 'Ungültiges Gerät: ' . $problem, 0);
                return self::STATUS_INVALID_DEVICE;
            }
        }
        $deviceIds = array_column($devices, 'actionVariableId');
        $settings = $this->readSettings();
        if ($settings === null) {
            return self::STATUS_INVALID_SETTING;
        }
        foreach ($settings as $setting) {
            if (!in_array($setting['deviceVariableId'], $deviceIds, true)) {
                $this->SendDebug('Settings', 'Einstellung ' . $setting['variableId'] . ': Gerät ' . $setting['deviceVariableId'] . ' ist keine Aktionsvariable aus der Geräteliste', 0);
                return self::STATUS_INVALID_SETTING;
            }
            if ($this->extraControl($setting['variableId']) === null) {
                $this->SendDebug('Settings', 'Einstellung ' . $setting['variableId'] . ': Variable fehlt, hat keine Aktion oder ihre Darstellung wird nicht unterstützt', 0);
                return self::STATUS_INVALID_SETTING;
            }
        }
        $alerts = $this->readAlerts();
        if ($alerts === null) {
            return self::STATUS_INVALID_ALERT;
        }
        foreach ($alerts as $alert) {
            if (!in_array($alert['deviceVariableId'], $deviceIds, true)) {
                $this->SendDebug('Alerts', 'Meldung ' . $alert['variableId'] . ': Gerät ' . $alert['deviceVariableId'] . ' ist keine Aktionsvariable aus der Geräteliste', 0);
                return self::STATUS_INVALID_ALERT;
            }
            if (!$this->isBooleanVariable($alert['variableId'])) {
                $this->SendDebug('Alerts', 'Meldung ' . $alert['variableId'] . ': Variable fehlt oder ist nicht Boolean', 0);
                return self::STATUS_INVALID_ALERT;
            }
        }
        return IS_ACTIVE;
    }

    // Meldet nur die Nachrichten der aktuell verknüpften Variablen und Medien an und alle übrigen ab.
    private function registerObjectMessages(array $devices, array $settings, array $alerts): void
    {
        $wanted = [];
        $watch = static function (int $variableId, array $messages) use (&$wanted): void
        {
            if ($variableId > 0 && IPS_VariableExists($variableId)) {
                foreach ($messages as $message) {
                    $wanted[$variableId][$message] = true;
                }
            }
        };
        foreach ($devices as $device) {
            // Der Wert der Aktionsvariable (z. B. ein Taster) ist für die Kachel ohne Bedeutung.
            $watch($device['actionVariableId'], [VM_DELETE]);
            $watch($device['statusVariableId'], self::VARIABLE_MESSAGES);
            $watch($device['reachableVariableId'], self::VARIABLE_MESSAGES);
            if ($device['image'] > 0 && IPS_MediaExists($device['image'])) {
                foreach (self::MEDIA_MESSAGES as $message) {
                    $wanted[$device['image']][$message] = true;
                }
            }
        }
        foreach (array_merge($settings, $alerts) as $item) {
            $watch($item['variableId'], self::VARIABLE_MESSAGES);
        }

        foreach ($this->GetMessageList() as $senderId => $messages) {
            if ($senderId === 0) {
                continue;
            }
            foreach ($messages as $message) {
                if (!isset($wanted[$senderId][$message])) {
                    $this->UnregisterMessage($senderId, $message);
                }
            }
        }
        foreach ($wanted as $senderId => $messages) {
            foreach (array_keys($messages) as $message) {
                $this->RegisterMessage($senderId, $message);
            }
        }
    }

    private function findDevice(int $actionVariableId): ?array
    {
        foreach ($this->readDevices() ?? [] as $device) {
            if ($device['actionVariableId'] === $actionVariableId) {
                return $device;
            }
        }
        return null;
    }

    // --------- Befehle ---------

    /**
     * Befehle der Aktionsvariable. Regel: ein eingetragener Wert ist der einzige Befehl; sonst alle Werte der
     * Aufzählung bzw. der Profil-Assoziationen; sonst bei Boolean der Wert true. Andere Variablen ohne Aufzählung
     * haben keinen Befehl, solange kein Wert eingetragen ist (der Wert wird nicht vermutet).
     *
     * @return array<int, array{value: bool|int|float|string, caption: string, icon: string, color: string}>
     */
    private function deviceCommands(array $device): array
    {
        $variableId = $device['actionVariableId'];
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return [];
        }
        $type = IPS_GetVariable($variableId)['VariableType'];

        $commands = [];
        foreach ($this->enumerationOptions($variableId) as $option) {
            $value = $this->typedValue($type, $option['value']);
            $commands[] = [
                'value'   => $value,
                'caption' => $option['caption'] !== '' ? $option['caption'] : $this->valueText($value),
                'icon'    => $option['icon'],
                'color'   => $option['color']
            ];
        }

        if ($device['actionValue'] !== '') {
            $value = $this->parseValue($type, $device['actionValue']);
            if ($value === null) {
                return [];
            }
            foreach ($commands as $command) {
                if ($this->sameValue($command['value'], $value)) {
                    return [$command];
                }
            }
            return [['value' => $value, 'caption' => $this->Translate('Start'), 'icon' => '', 'color' => '']];
        }
        if ($commands === [] && $type === VARIABLETYPE_BOOLEAN) {
            return [['value' => true, 'caption' => $this->Translate('Start'), 'icon' => '', 'color' => '']];
        }
        return $commands;
    }

    // Auswahlwert der Darstellung im Typ der Variable
    private function typedValue(int $type, int|float|string $value): bool|int|float|string
    {
        return match ($type) {
            VARIABLETYPE_BOOLEAN => (float) $value !== 0.0,
            VARIABLETYPE_INTEGER => (int) round((float) $value),
            VARIABLETYPE_FLOAT   => (float) $value,
            default              => (string) $value
        };
    }

    // Eingetragener Wert im Typ der Variable; null, wenn er nicht passt.
    private function parseValue(int $type, string $text): bool|int|float|string|null
    {
        switch ($type) {
            case VARIABLETYPE_BOOLEAN:
                $lower = strtolower($text);
                return in_array($lower, ['true', '1'], true) ? true : (in_array($lower, ['false', '0'], true) ? false : null);

            case VARIABLETYPE_INTEGER:
                return preg_match('/^-?\d+$/', $text) === 1 ? (int) $text : null;

            case VARIABLETYPE_FLOAT:
                $number = str_replace(',', '.', $text);
                return is_numeric($number) ? (float) $number : null;

            default:
                return $text;
        }
    }

    private function valueText(bool|int|float|string $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    // Gleicher Befehlswert: Wahrheitswerte und Texte exakt, Zahlen mit Rundungstoleranz (JSON macht aus 1.0 ggf. 1).
    private function sameValue(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b) || is_string($a) || is_string($b)) {
            return $a === $b;
        }
        return (is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) && abs($a - $b) < 1e-9;
    }

    private function runCommand(string $payload): void
    {
        $data = json_decode($payload, true);
        if (!is_array($data) || !is_int($data['device'] ?? null) || !array_key_exists('value', $data)) {
            $this->SendDebug('Run', 'Ungültige Anfrage', 0);
            return;
        }
        $variableId = $data['device'];

        // Nur Geräte dieser Instanz bedienen, und nur mit Befehlen, die sie anbieten.
        $device = $this->findDevice($variableId);
        if ($device === null || !$this->isAvailable($device)) {
            $this->SendDebug('Run', 'Gerät ist nicht verknüpft, ungültig oder nicht erreichbar: ' . $variableId, 0);
            return;
        }
        $command = null;
        foreach ($this->deviceCommands($device) as $candidate) {
            if ($this->sameValue($candidate['value'], $data['value'])) {
                $command = $candidate;
                break;
            }
        }
        if ($command === null) {
            $this->SendDebug('Run', 'Befehl ' . json_encode($data['value']) . ' wird von ' . $variableId . ' nicht angeboten', 0);
            return;
        }

        try {
            $success = RequestAction($variableId, $command['value']);
        } catch (Throwable $e) {
            $this->SendDebug('Run', 'Ausnahme bei Variable ' . $variableId . ': ' . $e->getMessage(), 0);
            $success = false;
        }
        if (!$success) {
            $this->LogMessage(sprintf($this->Translate('Command for variable %d failed.'), $variableId), KL_WARNING);
            $this->sendToTile(['type' => 'failed', 'id' => $variableId]);
            return;
        }
        $this->SendDebug('Run', 'Befehl ' . json_encode($command['value']) . ' an Variable ' . $variableId . ' gesendet', 0);
    }

    private function setSetting(string $payload): void
    {
        $data = json_decode($payload, true);
        if (!is_array($data) || !is_int($data['variable'] ?? null) || !array_key_exists('value', $data)) {
            $this->SendDebug('Setting', 'Ungültige Anfrage', 0);
            return;
        }
        $variableId = $data['variable'];

        // Nur Einstellungen bedienen, die einem Gerät dieser Instanz zugeordnet sind.
        $deviceIds = array_column($this->readDevices() ?? [], 'actionVariableId');
        $known = false;
        foreach ($this->readSettings() ?? [] as $setting) {
            if ($setting['variableId'] === $variableId && in_array($setting['deviceVariableId'], $deviceIds, true)) {
                $known = true;
                break;
            }
        }
        $control = $known ? $this->extraControl($variableId) : null;
        $value = $control !== null ? $this->extraValue($control, $variableId, $data['value']) : null;
        if ($value === null) {
            $this->SendDebug('Setting', 'Variable ' . $variableId . ' ist nicht zugeordnet, nicht bedienbar oder der Wert ist ungültig', 0);
            return;
        }

        try {
            $success = RequestAction($variableId, $value);
        } catch (Throwable $e) {
            $this->SendDebug('Setting', 'Ausnahme bei Variable ' . $variableId . ': ' . $e->getMessage(), 0);
            $success = false;
        }
        if (!$success) {
            $this->LogMessage(sprintf($this->Translate('Setting variable %d failed.'), $variableId), KL_WARNING);
            return;
        }
        $this->SendDebug('Setting', 'Variable ' . $variableId . ' auf ' . json_encode($value) . ' gesetzt', 0);
    }

    // --------- Kachel ---------

    private function defaultLabel(int $variableId): string
    {
        if (!IPS_VariableExists($variableId)) {
            return '';
        }
        // Aktionsvariablen heißen oft nur "Make" o. ä.; der Gerätename ist dann aussagekräftiger.
        $parentId = IPS_GetParent($variableId);
        return $parentId > 0 && IPS_InstanceExists($parentId) ? IPS_GetName($parentId) : IPS_GetName($variableId);
    }

    private function statusText(int $variableId): string
    {
        if ($variableId <= 0 || !IPS_VariableExists($variableId)) {
            return '';
        }
        try {
            $text = trim((string) GetValueFormatted($variableId));
        } catch (Throwable $e) {
            $text = '';
        }
        return $text !== '' ? $text : $this->valueText(GetValue($variableId));
    }

    // Beschriftungen der aktiven Meldungen eines Geräts; Meldung aktiv = Boolean true (bzw. false bei Umkehrung).
    private function activeAlerts(int $deviceVariableId, array $alerts): array
    {
        $active = [];
        foreach ($alerts as $alert) {
            if ($alert['deviceVariableId'] !== $deviceVariableId || !$this->isBooleanVariable($alert['variableId'])) {
                continue;
            }
            if (GetValueBoolean($alert['variableId']) !== $alert['invert']) {
                $active[] = $alert['label'] !== '' ? $alert['label'] : IPS_GetName($alert['variableId']);
            }
        }
        return $active;
    }

    // Veränderlicher Teil eines Geräts: Verfügbarkeit, Statustext und aktive Meldungen.
    private function entryState(array $device, array $alerts): array
    {
        $valid = $this->isValidDevice($device);
        return [
            'id'        => $device['actionVariableId'],
            'available' => $valid && $this->isAvailable($device),
            'reachable' => !$valid || $device['reachableVariableId'] === 0 || GetValueBoolean($device['reachableVariableId']),
            'text'      => $valid ? $this->statusText($device['statusVariableId']) : '',
            'alerts'    => $valid ? $this->activeAlerts($device['actionVariableId'], $alerts) : []
        ];
    }

    /**
     * Einstellungen je Gerät für die Vollaktualisierung.
     *
     * @return array<int, array<int, array>> Aktionsvariablen-ID => Liste der Einstellungen
     */
    private function buildSettings(): array
    {
        $byDevice = [];
        foreach ($this->readSettings() ?? [] as $setting) {
            $control = $this->extraControl($setting['variableId']);
            $label = $setting['label'];
            if ($label === '' && $setting['variableId'] > 0 && IPS_VariableExists($setting['variableId'])) {
                $label = IPS_GetName($setting['variableId']);
            }
            $byDevice[$setting['deviceVariableId']][] = ['label' => $label, 'control' => $control] + $this->extraState($setting['variableId'], $control);
        }
        return $byDevice;
    }

    private function buildFullState(): array
    {
        $tiles = [];
        $settings = $this->buildSettings();
        $alerts = $this->readAlerts() ?? [];
        foreach ($this->readDevices() ?? [] as $device) {
            $commands = $this->deviceCommands($device);
            $icon = $device['icon'] !== '' ? $device['icon'] : ($commands[0]['icon'] ?? '');
            $tiles[] = $this->entryState($device, $alerts) + [
                'label'     => $device['label'] !== '' ? $device['label'] : $this->defaultLabel($device['actionVariableId']),
                'showLabel' => $device['showLabel'],
                'icon'      => $icon !== '' ? $icon : self::DEFAULT_ICON,
                'image'     => $this->readImageDataUrl($device['image']),
                'confirm'   => $device['confirm'],
                'commands'  => $commands,
                'settings'  => $settings[$device['actionVariableId']] ?? [],
                'hasAlerts' => in_array($device['actionVariableId'], array_column($alerts, 'deviceVariableId'), true)
            ];
        }

        return [
            'type'       => 'full',
            // Für openObject(): Die Kachel öffnet sich damit selbst maximiert, wenn das Menü in ihr zu eng wäre.
            'instance'   => $this->InstanceID,
            // Rücksprung nach dem Schließen des Menüs in der maximierten Kachel (openObject mit Kategorie)
            'category'   => $this->returnCategory(),
            'showStatus' => $this->ReadPropertyBoolean('ShowStatus'),
            'entries'    => $tiles
        ];
    }

    // Kategorie der Visualisierung, in der die Kachel steht; 0 = kein Rücksprung. Die Kategorie der Instanz selbst ist
    // in der Visualisierung oft nicht erreichbar (Kachel über Link), daher wird sie nicht automatisch ermittelt. Welcher
    // Wert bei „Kein(e)“ gespeichert wird, ist nicht dokumentiert; nur vorhandene Kategorien zählen.
    private function returnCategory(): int
    {
        $id = $this->ReadPropertyInteger('ReturnCategory');
        return $id > 0 && IPS_CategoryExists($id) ? $id : 0;
    }

    private function buildStates(): array
    {
        $states = [];
        $alerts = $this->readAlerts() ?? [];
        foreach ($this->readDevices() ?? [] as $device) {
            $states[] = $this->entryState($device, $alerts);
        }
        $settings = [];
        foreach ($this->readSettings() ?? [] as $setting) {
            $settings[$setting['variableId']] = $this->extraState($setting['variableId'], $this->extraControl($setting['variableId']));
        }
        return ['type' => 'states', 'states' => $states, 'settings' => array_values($settings)];
    }

    private function updateVisualization(): void
    {
        $this->sendToTile($this->buildFullState());
    }

    private function updateStates(): void
    {
        $this->sendToTile($this->buildStates());
    }

    private function sendToTile(array $message): void
    {
        try {
            $this->UpdateVisualizationValue(json_encode($message, JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            $this->SendDebug('Visualization', 'Kachelzustand konnte nicht übertragen werden: ' . $e->getMessage(), 0);
        }
    }
}
