<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\TestCase;

// QuickDevice: Konfiguration, Befehle, Einstellungen, Meldungen und Kachelzustand (Beispiel Kaffeemaschine über Home Assistant)
class QuickDeviceTest extends TestCase
{
    private const MODULE = '{064956AB-C8CE-FA42-AADC-C9F06C4CA4D8}';
    // Taster wie button_make: Integer mit Aufzählung, einzige Option 0 = Make
    private const MAKE_OPTIONS = [['Value' => 0, 'Caption' => 'Make', 'IconActive' => false, 'IconValue' => '', 'Color' => -1]];
    private const MOWER_OPTIONS = [
        ['Value' => 1, 'Caption' => 'Start', 'IconActive' => true, 'IconValue' => 'play', 'Color' => -1],
        ['Value' => 2, 'Caption' => 'Pause', 'IconActive' => true, 'IconValue' => 'pause', 'Color' => -1],
        ['Value' => 3, 'Caption' => 'Dock', 'IconActive' => true, 'IconValue' => 'house', 'Color' => 0x00FF00]
    ];
    private const PRODUCT_OPTIONS = [
        ['Value' => 'Espresso', 'Caption' => 'Espresso', 'IconActive' => false, 'IconValue' => '', 'Color' => -1],
        ['Value' => 'Coffee', 'Caption' => 'Coffee', 'IconActive' => false, 'IconValue' => '', 'Color' => -1]
    ];

    private int $actionScript = 0;

    protected function setUp(): void
    {
        parent::setUp();
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $GLOBALS['QDV_FAIL'] = [];
        $GLOBALS['QDV_ACTIONS'] = [];

        // Aktionsskript wie die Geräteaktion: merkt sich den Wert und setzt ihn, sofern kein Fehler simuliert wird.
        $this->actionScript = IPS_CreateScript(0);
        IPS_SetScriptContent($this->actionScript, '<?php
            if (!empty($GLOBALS["QDV_FAIL"][$_IPS["VARIABLE"]])) {
                throw new Exception("Simulierter Gerätefehler");
            }
            $GLOBALS["QDV_ACTIONS"][] = [$_IPS["VARIABLE"], $_IPS["VALUE"]];
            SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
    }

    // --------- Konfiguration ---------

    public function testInstanceWithoutDevicesIsInactive(): void
    {
        $this->assertSame(IS_INACTIVE, $this->instanceStatus($this->createQuickDevice([])));
    }

    public function testTileSupportsFullscreen(): void
    {
        $module = $this->createQuickDevice([]);

        $this->assertSame(INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN, IPS_GetInstance($this->instanceID($module))['InstanceVisualizationType']);
    }

    public function testTileKnowsInstanceAndReturnCategory(): void
    {
        $module = $this->createQuickDevice([]);
        $id = $this->instanceID($module);
        $state = $this->call($module, 'buildFullState');
        $this->assertSame($id, $state['instance']);
        // Ohne Einstellung kein Rücksprung, auch nicht bei einem nicht dokumentierten Wert für „Kein(e)“
        $this->assertSame(0, $state['category']);
        IPS_SetProperty($id, 'ReturnCategory', 1);
        IPS_ApplyChanges($id);
        $this->assertSame(0, $this->call($module, 'buildFullState')['category']);

        $category = IPS_CreateCategory();
        IPS_SetProperty($id, 'ReturnCategory', $category);
        IPS_ApplyChanges($id);

        $this->assertSame($category, $this->call($module, 'buildFullState')['category']);
    }

    public function testIntegerButtonWithSingleOptionIsValid(): void
    {
        $make = $this->createMake();
        $module = $this->createQuickDevice([$this->device($make)]);

        $this->assertSame(IS_ACTIVE, $this->instanceStatus($module));
        $tile = $this->tile($module);
        $this->assertSame([['value' => 0, 'caption' => 'Make', 'icon' => '', 'color' => '']], $tile['commands']);
        $this->assertSame('Make', $tile['label']);
        $this->assertSame('play', $tile['icon']);
        $this->assertTrue($tile['available']);
    }

    public function testIntegerWithoutPresentationNeedsAValue(): void
    {
        $plain = $this->createVariable(VARIABLETYPE_INTEGER, 0);

        $this->assertSame(201, $this->instanceStatus($this->createQuickDevice([$this->device($plain)])));
        $this->assertSame(IS_ACTIVE, $this->instanceStatus($this->createQuickDevice([$this->device($plain, ['actionValue' => '5'])])));
        $this->assertSame(201, $this->instanceStatus($this->createQuickDevice([$this->device($plain, ['actionValue' => 'abc'])])));
    }

    public function testBooleanWithoutPresentationSendsTrue(): void
    {
        $button = $this->createVariable(VARIABLETYPE_BOOLEAN, false);
        $module = $this->createQuickDevice([$this->device($button)]);

        $this->assertSame([true], array_column($this->tile($module)['commands'], 'value'));
        $this->sendRun($module, $button, true);
        $this->assertSame([[$button, true]], $GLOBALS['QDV_ACTIONS']);
    }

    public function testVariableWithoutActionIsInvalid(): void
    {
        $make = $this->createVariable(VARIABLETYPE_INTEGER, 0, $this->enumeration(self::MAKE_OPTIONS), false);
        $module = $this->createQuickDevice([$this->device($make)]);

        $this->assertSame(201, $this->instanceStatus($module));
        $this->assertFalse($this->tile($module)['available']);
    }

    public function testUnreadableListSetsErrorStatusAndKeepsProperty(): void
    {
        $module = $this->createQuickDevice([], [], [], '{broken');

        $this->assertSame(202, $this->instanceStatus($module));
        $this->assertSame('{broken', IPS_GetProperty($this->instanceID($module), 'Devices'));
        $this->assertSame([], $this->call($module, 'buildFullState')['entries']);
    }

    public function testSettingAndAlertMustBelongToAListedDevice(): void
    {
        $make = $this->createMake();
        $product = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', $this->enumeration(self::PRODUCT_OPTIONS));
        $water = $this->createVariable(VARIABLETYPE_BOOLEAN, false);

        $foreignSetting = $this->createQuickDevice([$this->device($make)], [['deviceVariable' => 99999, 'variable' => $product, 'label' => '']]);
        $foreignAlert = $this->createQuickDevice([$this->device($make)], [], [['deviceVariable' => 99999, 'variable' => $water, 'label' => '', 'invert' => false]]);
        $integerAlert = $this->createQuickDevice([$this->device($make)], [], [['deviceVariable' => $make, 'variable' => $this->createVariable(VARIABLETYPE_INTEGER, 0), 'label' => '', 'invert' => false]]);

        $this->assertSame(203, $this->instanceStatus($foreignSetting));
        $this->assertSame(204, $this->instanceStatus($foreignAlert));
        $this->assertSame(204, $this->instanceStatus($integerAlert));
    }

    public function testMessagesFollowTheConfiguredVariables(): void
    {
        $make = $this->createMake();
        $status = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', null, false);
        $reachable = $this->createVariable(VARIABLETYPE_BOOLEAN, true, null, false);
        $product = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', $this->enumeration(self::PRODUCT_OPTIONS));
        $water = $this->createVariable(VARIABLETYPE_BOOLEAN, false, null, false);
        $module = $this->createQuickDevice(
            [$this->device($make, ['statusVariable' => $status, 'reachableVariable' => $reachable])],
            [['deviceVariable' => $make, 'variable' => $product, 'label' => '']],
            [['deviceVariable' => $make, 'variable' => $water, 'label' => '', 'invert' => false]]
        );

        $messages = $this->call($module, 'GetMessageList');
        $this->assertSame([VM_DELETE], array_values($messages[$make]));
        foreach ([$status, $reachable, $product, $water] as $id) {
            $this->assertEqualsCanonicalizing([VM_UPDATE, VM_DELETE], $messages[$id]);
        }

        IPS_SetProperty($this->instanceID($module), 'Devices', '[]');
        IPS_SetProperty($this->instanceID($module), 'Settings', '[]');
        IPS_SetProperty($this->instanceID($module), 'Alerts', '[]');
        IPS_ApplyChanges($this->instanceID($module));

        $this->assertSame([0], array_keys($this->call($module, 'GetMessageList')));
    }

    // --------- Befehle ---------

    public function testRunSendsTheCommandViaRequestAction(): void
    {
        $make = $this->createMake();
        $module = $this->createQuickDevice([$this->device($make)]);

        $this->sendRun($module, $make, 0);

        $this->assertSame([[$make, 0]], $GLOBALS['QDV_ACTIONS']);
    }

    public function testCommandsNotOfferedAreRejected(): void
    {
        $make = $this->createMake();
        $mower = $this->createVariable(VARIABLETYPE_INTEGER, 0, $this->enumeration(self::MOWER_OPTIONS));
        $module = $this->createQuickDevice([$this->device($make), $this->device($mower)]);

        $this->sendRun($module, $make, 1);
        $this->sendRun($module, $mower, 7);
        $this->sendRun($module, $mower, '3');
        $this->sendRun($module, 12345, 0);
        $module->RequestAction('Run', 'kein json');

        $this->assertSame([], $GLOBALS['QDV_ACTIONS']);
    }

    public function testDeviceWithSeveralCommandsOffersAll(): void
    {
        $mower = $this->createVariable(VARIABLETYPE_INTEGER, 0, $this->enumeration(self::MOWER_OPTIONS));
        $module = $this->createQuickDevice([$this->device($mower)]);

        $tile = $this->tile($module);
        $this->assertSame([1, 2, 3], array_column($tile['commands'], 'value'));
        $this->assertSame('#00FF00', $tile['commands'][2]['color']);
        // Ohne eigenes Icon das Icon des ersten Befehls
        $this->assertSame('play', $tile['icon']);

        $this->sendRun($module, $mower, 3);
        $this->assertSame([[$mower, 3]], $GLOBALS['QDV_ACTIONS']);
    }

    public function testEnteredValueRestrictsToOneCommand(): void
    {
        $mower = $this->createVariable(VARIABLETYPE_INTEGER, 0, $this->enumeration(self::MOWER_OPTIONS));
        $module = $this->createQuickDevice([$this->device($mower, ['actionValue' => '3'])]);

        $this->assertSame([['value' => 3, 'caption' => 'Dock', 'icon' => 'house', 'color' => '#00FF00']], $this->tile($module)['commands']);
        $this->sendRun($module, $mower, 1);
        $this->assertSame([], $GLOBALS['QDV_ACTIONS']);
    }

    public function testUnreachableDeviceIsNotOperated(): void
    {
        $make = $this->createMake();
        $reachable = $this->createVariable(VARIABLETYPE_BOOLEAN, false, null, false);
        $module = $this->createQuickDevice([$this->device($make, ['reachableVariable' => $reachable])]);

        $this->assertSame(IS_ACTIVE, $this->instanceStatus($module));
        $tile = $this->tile($module);
        $this->assertFalse($tile['available']);
        $this->assertFalse($tile['reachable']);

        $this->sendRun($module, $make, 0);
        $this->assertSame([], $GLOBALS['QDV_ACTIONS']);

        SetValue($reachable, true);
        $this->sendRun($module, $make, 0);
        $this->assertSame([[$make, 0]], $GLOBALS['QDV_ACTIONS']);
    }

    public function testOptionalVariablesWithoutSelectionAreIgnored(): void
    {
        $make = $this->createMake();
        $status = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', null, false);
        $reachable = $this->createVariable(VARIABLETYPE_BOOLEAN, false, null, false);
        // Was bei „Kein(e)“ gespeichert wird, ist nicht dokumentiert (Standardwert 1); gelöschte Variablen ebenso.
        IPS_DeleteVariable($status);
        IPS_DeleteVariable($reachable);
        $module = $this->createQuickDevice([
            $this->device($make, ['statusVariable' => 1, 'reachableVariable' => 1]),
            $this->device($make, ['statusVariable' => $status, 'reachableVariable' => $reachable])
        ]);

        $this->assertSame(IS_ACTIVE, $this->instanceStatus($module));
        foreach ([0, 1] as $index) {
            $tile = $this->tile($module, $index);
            $this->assertTrue($tile['available']);
            $this->assertSame('', $tile['text']);
        }
        $this->sendRun($module, $make, 0);
        $this->assertSame([[$make, 0]], $GLOBALS['QDV_ACTIONS']);
    }

    public function testReachabilityMustBeBoolean(): void
    {
        $make = $this->createMake();
        $integer = $this->createVariable(VARIABLETYPE_INTEGER, 1, null, false);

        $this->assertSame(201, $this->instanceStatus($this->createQuickDevice([$this->device($make, ['reachableVariable' => $integer])])));
    }

    public function testFailingActionDoesNotThrow(): void
    {
        $make = $this->createMake();
        $module = $this->createQuickDevice([$this->device($make)]);
        $GLOBALS['QDV_FAIL'][$make] = true;

        // Die Skriptausführung der Stubs lässt bei einer Ausnahme ihren Ausgabepuffer offen; hier wieder schließen.
        $level = ob_get_level();
        $this->sendRun($module, $make, 0);
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        $this->assertSame([], $GLOBALS['QDV_ACTIONS']);
    }

    public function testUnknownActionThrows(): void
    {
        $module = $this->createQuickDevice([]);

        $this->expectException(Exception::class);
        $module->RequestAction('Unknown', 0);
    }

    // --------- Einstellungen ---------

    public function testSettingsAreOfferedAndSet(): void
    {
        $make = $this->createMake();
        $product = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', $this->enumeration(self::PRODUCT_OPTIONS), true, 'Product');
        $module = $this->createQuickDevice([$this->device($make)], [['deviceVariable' => $make, 'variable' => $product, 'label' => '']]);

        $setting = $this->tile($module)['settings'][0];
        $this->assertSame('Product', $setting['label']);
        $this->assertSame('buttons', $setting['control']['type']);
        $this->assertSame('Coffee', $setting['value']);

        $module->RequestAction('Setting', json_encode(['variable' => $product, 'value' => 'Espresso']));
        $module->RequestAction('Setting', json_encode(['variable' => $product, 'value' => 'Tee']));

        $this->assertSame([[$product, 'Espresso']], $GLOBALS['QDV_ACTIONS']);
    }

    public function testSettingOfOtherVariableIsRejected(): void
    {
        $make = $this->createMake();
        $other = $this->createVariable(VARIABLETYPE_STRING, 'Coffee', $this->enumeration(self::PRODUCT_OPTIONS));
        $module = $this->createQuickDevice([$this->device($make)]);

        $module->RequestAction('Setting', json_encode(['variable' => $other, 'value' => 'Espresso']));

        $this->assertSame([], $GLOBALS['QDV_ACTIONS']);
    }

    // --------- Meldungen und Status ---------

    public function testActiveAlertsAndStatusText(): void
    {
        $make = $this->createMake();
        $status = $this->createVariable(VARIABLETYPE_STRING, 'Hotwater Portion(normal)', null, false);
        $water = $this->createVariable(VARIABLETYPE_BOOLEAN, false, null, false, 'Fill Water');
        $tray = $this->createVariable(VARIABLETYPE_BOOLEAN, false, null, false, 'Empty Tray');
        $module = $this->createQuickDevice(
            [$this->device($make, ['statusVariable' => $status])],
            [],
            [
                ['deviceVariable' => $make, 'variable' => $water, 'label' => '', 'invert' => false],
                ['deviceVariable' => $make, 'variable' => $tray, 'label' => 'Schale leeren', 'invert' => true]
            ]
        );

        $tile = $this->tile($module);
        $this->assertSame('Hotwater Portion(normal)', $tile['text']);
        $this->assertTrue($tile['hasAlerts']);
        // Schale: Meldung bei false
        $this->assertSame(['Schale leeren'], $tile['alerts']);

        SetValue($water, true);
        SetValue($tray, true);
        $states = $this->call($module, 'buildStates');
        $this->assertSame('states', $states['type']);
        $this->assertSame(['Fill Water'], $states['states'][0]['alerts']);
        // Meldungen sperren die Bedienung nicht.
        $this->assertTrue($states['states'][0]['available']);
    }

    public function testDeletedActionVariableShowsUnavailable(): void
    {
        $make = $this->createMake();
        $module = $this->createQuickDevice([$this->device($make)]);

        IPS_DeleteVariable($make);
        $module->MessageSink(0, $make, VM_DELETE, []);

        $this->assertSame(201, $this->instanceStatus($module));
        $this->assertFalse($this->tile($module)['available']);
        $this->assertSame([], $this->tile($module)['commands']);
    }

    public function testFormOffersListedDevicesForSettingsAndAlerts(): void
    {
        $make = $this->createMake();
        $water = $this->createVariable(VARIABLETYPE_INTEGER, 220, null, true, 'Water Amount');
        // Falsch zugeordnete Einstellung (Gerät = Einstellungsvariable) bleibt sichtbar und als fehlerhaft erkennbar.
        $module = $this->createQuickDevice([$this->device($make, ['label' => 'Jura'])], [['deviceVariable' => $water, 'variable' => $water, 'label' => '']]);

        $form = json_decode($module->GetConfigurationForm(), true);
        $columns = [];
        foreach ($form['elements'] as $element) {
            foreach ($element['items'] ?? [] as $item) {
                if (($item['type'] ?? '') === 'List') {
                    $columns[$item['name']] = array_column($item['columns'], null, 'name')['deviceVariable'];
                }
            }
        }

        $this->assertSame(['Settings', 'Alerts'], array_keys($columns));
        foreach ($columns as $column) {
            $this->assertSame('Select', $column['edit']['type']);
            $this->assertSame($make, $column['add']);
            $this->assertSame([
                ['caption' => 'Jura (Make, #' . $make . ')', 'value' => $make],
                ['caption' => 'Not in the device list (#' . $water . ')', 'value' => $water]
            ], $column['edit']['options']);
        }
        $this->assertSame(203, $this->instanceStatus($module));
    }

    public function testTileTemplateContainsInitialState(): void
    {
        $make = $this->createMake();
        $module = $this->createQuickDevice([$this->device($make, ['label' => '<b>Jura</b>'])]);

        $html = $module->GetVisualizationTile();

        $this->assertStringNotContainsString('__QUICKDEVICE_INITIAL_STATE__', $html);
        $this->assertStringNotContainsString('<b>Jura</b>', $html);
        $this->assertStringContainsString(trim(json_encode('<b>Jura</b>', JSON_HEX_TAG), '"'), $html);
        $this->assertStringContainsString('<script src="/icons.js"></script>', $html);
    }

    private function createVariable(int $type, mixed $value, ?array $presentation = null, bool $withAction = true, string $name = ''): int
    {
        $id = IPS_CreateVariable($type);
        IPS_SetName($id, $name !== '' ? $name : 'Variable ' . $id);
        SetValue($id, $value);
        if ($presentation !== null) {
            IPS_SetVariableCustomPresentation($id, $presentation);
        }
        if ($withAction) {
            IPS_SetVariableCustomAction($id, $this->actionScript);
        }
        return $id;
    }

    private function enumeration(array $options): array
    {
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($options)];
    }

    private function createMake(): int
    {
        return $this->createVariable(VARIABLETYPE_INTEGER, 0, $this->enumeration(self::MAKE_OPTIONS), true, 'Make');
    }

    private function device(int $actionID, array $overrides = []): array
    {
        return array_merge([
            'actionVariable'    => $actionID,
            'actionValue'       => '',
            'label'             => '',
            'showLabel'         => true,
            'icon'              => '',
            'image'             => 0,
            'confirm'           => false,
            'statusVariable'    => 0,
            'reachableVariable' => 0
        ], $overrides);
    }

    private function createQuickDevice(array $devices, array $settings = [], array $alerts = [], ?string $rawDevices = null): QuickDevice
    {
        $id = IPS_CreateInstance(self::MODULE);
        IPS_SetProperty($id, 'Devices', $rawDevices ?? json_encode($devices));
        IPS_SetProperty($id, 'Settings', json_encode($settings));
        IPS_SetProperty($id, 'Alerts', json_encode($alerts));
        IPS_ApplyChanges($id);
        return IPS\InstanceManager::getInstanceInterface($id);
    }

    private function instanceID(QuickDevice $module): int
    {
        return (new ReflectionProperty($module, 'InstanceID'))->getValue($module);
    }

    private function instanceStatus(QuickDevice $module): int
    {
        return IPS_GetInstance($this->instanceID($module))['InstanceStatus'];
    }

    private function call(object $object, string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
    }

    private function tile(QuickDevice $module, int $index = 0): array
    {
        return $this->call($module, 'buildFullState')['entries'][$index];
    }

    private function sendRun(QuickDevice $module, int $device, mixed $value): void
    {
        $module->RequestAction('Run', json_encode(['device' => $device, 'value' => $value]));
    }
}
