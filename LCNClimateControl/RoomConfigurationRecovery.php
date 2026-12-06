<?php
declare(strict_types=1);

/** Local Symcon configuration reads only; no LCN or plant commands. */
trait LCNClimateRoomConfigurationRecovery
{
    private function ReadS1EnabledOnce(int $id): ?bool
    {
        $property = null;
        $json = null;
        try {
            if (function_exists('IPS_GetProperty')) {
                $value = IPS_GetProperty($id, 'S1TargetEnabled');
                if (is_bool($value)) {
                    $property = $value;
                }
            }
        } catch (Throwable $e) {
            $this->SendDebug('S1ConfigProperty', '#' . $id . ': ' . $e->getMessage(), 0);
        }
        try {
            $raw = IPS_GetConfiguration($id);
            if (is_string($raw) && $raw !== '') {
                $cfg = json_decode($raw, true);
                if (is_array($cfg) && is_bool($cfg['S1TargetEnabled'] ?? null)) {
                    $json = $cfg['S1TargetEnabled'];
                }
            }
        } catch (Throwable $e) {
            $this->SendDebug('S1ConfigJSON', '#' . $id . ': ' . $e->getMessage(), 0);
        }
        // Never interpret contradictory native sources as a positive proof.
        if ($property !== null && $json !== null && $property !== $json) {
            return null;
        }
        return $property ?? $json;
    }

    private function ReadVerifiedS1Enabled(int $id): ?bool
    {
        $first = $this->ReadS1EnabledOnce($id);
        if ($first === true) {
            return true;
        }
        // A transient negative during module reload must not become a
        // permanent exclusion. Retry locally; require two positive reads
        // after any initial failure. Unknown/conflicting results fail closed.
        IPS_Sleep(100);
        $second = $this->ReadS1EnabledOnce($id);
        IPS_Sleep(100);
        $third = $this->ReadS1EnabledOnce($id);
        if ($second === true && $third === true) {
            return true;
        }
        return $first === false && $second === false && $third === false ? false : null;
    }

    private function HasOnlyS1ConfigurationErrors(): bool
    {
        if ($this->GetBuffer('ConfigurationValid') !== '0') {
            return false;
        }
        $errors = json_decode($this->GetBuffer('ConfigurationErrors'), true);
        if (!is_array($errors) || $errors === []) {
            return false;
        }
        foreach ($errors as $error) {
            if (!is_string($error) || !preg_match(
                '/: LCN-Value-Instanz #\d+: S1TargetEnabled (?:ist deaktiviert\.|nicht eindeutig auslesbar \(Property\/JSON\); keine Freigabe\.)$/D',
                $error
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * Reattach missing rooms only in idle HEIZEN after validating the entire
     * configured room list. Do not call ApplyChanges, reset jobs, clear any
     * lock/fallback attribute, change operating mode or send commands.
     */
    public function RecoverS1RoomConfiguration(): void
    {
        $semaphore = 'LCNC_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 1000)) {
            return;
        }
        try {
            if (!$this->HasOnlyS1ConfigurationErrors()) {
                $this->SetTimerInterval('S1ConfigRecovery', 0);
                return;
            }
            if ($this->GetMode() !== self::MODE_HEATING || $this->IsBusy()
                || $this->GetPendingMode() !== null || $this->GetPendingCoolingRequests() !== []
                || $this->M11ProbeActive() || $this->CoolingCommissionActive()
                || IPS_HasChanges($this->InstanceID)) {
                return;
            }
            foreach (['DirectCoolingLocks', 'DirectCoolingLockMappings',
                'DirectCoolingReleaseAttempts', 'CoolingStates'] as $name) {
                $data = json_decode($this->ReadAttributeString($name), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data) || ($name === 'CoolingStates'
                    ? count(array_filter($data)) !== 0 : $data !== [])) {
                    return;
                }
            }
            $existing = [];
            foreach ($this->GetRuntimeRooms() as $room) {
                $existing[(int) $room['TargetVariable']] = $room;
            }
            $validated = [];
            $routes = [];
            $missing = [];
            foreach ($this->GetRooms() as $room) {
                if (!$room['Enabled']) {
                    continue;
                }
                $target = (int) $room['TargetVariable'];
                $route = implode('|', [(string) $room['SendModule'], $room['Table'],
                    (string) $room['UpKey'], (string) $room['DownKey']]);
                if (isset($validated[$target]) || isset($routes[$route])
                    || !$this->ValidateRoom($room, false)) {
                    return;
                }
                // Do not repair an unrelated configuration change.
                if (isset($existing[$target]) && $existing[$target] !== $room) {
                    return;
                }
                if (!isset($existing[$target])) {
                    $missing[] = $room;
                }
                $validated[$target] = $room;
                $routes[$route] = true;
            }
            if ($missing === [] || array_diff_key($existing, $validated) !== []) {
                return;
            }
            // Existing objects/IDs and all persistent safety evidence remain
            // intact. Append only missing registrations and publish the full
            // list atomically after all registration calls succeed.
            $position = 100 + 10 * count($existing);
            foreach ($missing as $room) {
                $this->RegisterRuntimeRoom($room, $position);
                $position += 10;
            }
            $this->SetRuntimeRooms(array_values($validated));
            $this->SetBuffer('ConfigurationErrors', '[]');
            $this->SetBuffer('ConfigurationValid', '1');
            $this->SetTimerInterval('S1ConfigRecovery', 0);
            $this->RefreshRuntimeStatus();
            $this->UpdateChatGPTDiagnostic();
            $this->PushVisualizationState();
            $this->SendDebug('S1ConfigRecovery', count($missing) . ' Raum/Raeume wieder eingebunden.', 0);
        } catch (Throwable $e) {
            $this->SendDebug('S1ConfigRecovery', $e->getMessage(), 0);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }
}
