<?php

declare(strict_types=1);

// Verknüpfte Objekte als Referenzen der Instanz, damit die Referenzsuche von IP-Symcon die Instanz findet
trait QuickSwitchReferences
{
    // Registriert die übergebenen Objekte als Referenz und meldet alle übrigen ab.
    private function updateReferences(array $objectIds): void
    {
        $registered = $this->GetReferenceList();
        foreach (array_diff($registered, $objectIds) as $objectId) {
            $this->UnregisterReference($objectId);
        }
        foreach (array_diff($objectIds, $registered) as $objectId) {
            $this->RegisterReference($objectId);
        }
    }
}
