<?php

namespace App\Services;

use App\Exceptions\LicenseSignatureException;
use App\Models\BusinessSetting;
use App\Models\Rubro;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LicenseSyncService
{
    public const BLOCK_REASON_TRIAL_EXPIRED = 'trial_expired';

    public const BLOCK_REASON_SUBSCRIPTION_EXPIRED = 'subscription_expired';

    public const BLOCK_REASON_SUSPENDED = 'suspended';

    public const BLOCK_REASON_OFFLINE_GRACE = 'offline_grace_expired';

    public const BLOCK_REASON_CLOCK_TAMPERED = 'clock_tampered';

    public const DB_ACTIVITY_CACHE_KEY = 'pos_lic_db_hwm';

    private function getSetting(string $key, $default = null)
    {
        $setting = BusinessSetting::where('key', $key)->first();

        return $setting ? $setting->value : $default;
    }

    private function setSetting(string $key, $value): void
    {
        BusinessSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    /**
     * Alinea el Rubro principal del sistema (y rubros secundarios si es polirrubro mixto)
     * con el tipo de negocio de la licencia. Un fallo aquí jamás debe interrumpir
     * la sincronización de licencia y flags.
     *
     * @param  array<int, string>  $secondaryTypes
     */
    private function syncSystemRubro(?string $businessType, array $secondaryTypes = []): void
    {
        try {
            app(SystemRubroSyncService::class)->sync($businessType, $secondaryTypes);
        } catch (\Throwable $e) {
            Log::error('Error al sincronizar el rubro principal con el tipo de negocio: '.$e->getMessage());
        }
    }

    /**
     * Computa el sello criptográfico HMAC-SHA256 sobre el estado local de la licencia (L-09).
     */
    public static function computeLocalIntegritySeal(
        string $plan,
        string $planMode,
        string $isLifetime,
        string $featuresJson
    ): string {
        $secret = (string) (config('app.key') ?: 'pos-local-integrity-fallback');
        $canonical = implode('|', [
            strtolower(trim($plan)),
            strtolower(trim($planMode)),
            trim($isLifetime),
            trim($featuresJson),
        ]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * Verifica que los ajustes críticos de licencia en BD no hayan sido adulterados manualmente (ej. SQL directo a 'lifetime').
     * Si aún no existe sello en BD (clientes en producción pre-actualización), retorna true (retrocompatible).
     */
    public static function verifyLocalIntegrity(): bool
    {
        $storedSeal = BusinessSetting::where('key', 'license_integrity_hash')->value('value');
        $plan = (string) (BusinessSetting::where('key', 'app_plan')->value('value') ?? 'basic');
        $planMode = (string) (BusinessSetting::where('key', 'license_plan_mode')->value('value') ?? 'saas');
        $isLifetime = (string) (BusinessSetting::where('key', 'license_is_lifetime')->value('value') ?? '0');
        $legacyPlan = BusinessSetting::where('key', 'license_plan')->value('value');

        if ($legacyPlan !== null && $legacyPlan !== '' && strtolower((string) $legacyPlan) !== strtolower($plan)) {
            return false;
        }

        if ($storedSeal === null || $storedSeal === '') {
            // F-LIC-01: Impedir bypass por borrado físico de la fila `license_integrity_hash`
            // cuando se intenta forzar 'lifetime' en BD, preservando retrocompatibilidad v1.8.5 SaaS.
            if (
                strtolower($planMode) === 'lifetime'
                || $isLifetime === '1'
                || strtolower($isLifetime) === 'true'
                || strtolower($plan) === 'lifetime'
                || ($legacyPlan !== null && strtolower((string) $legacyPlan) === 'lifetime')
            ) {
                return false;
            }

            return true;
        }

        $featuresJson = (string) (BusinessSetting::where('key', 'license_features_dict')->value('value') ?? '{}');

        $expectedSeal = self::computeLocalIntegritySeal($plan, $planMode, $isLifetime, $featuresJson);

        return hash_equals($expectedSeal, (string) $storedSeal);
    }

    /**
     * Construye la cadena canónica firmada por el servidor. Debe coincidir byte a byte con
     * LicenseValidationController::buildCanonicalPayload() en pos-license-server.
     */
    public static function buildCanonicalPayload(array $data, string $installationId): string
    {
        $features = is_array($data['features'] ?? null) ? $data['features'] : [];
        ksort($features);

        return implode('|', [
            (string) ($data['status'] ?? ''),
            (string) ($data['plan'] ?? ''),
            (string) ($data['plan_type'] ?? ''),
            (string) ($data['business_type'] ?? ''),
            $installationId,
            (string) ($data['expires_at'] ?? ''),
            (string) ($data['server_time'] ?? ''),
            (string) ($data['nonce'] ?? ''),
            json_encode($features, JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * Verifica la firma asimétrica Ed25519 del servidor de licencias (FINDING-LIC-01, L-01, L-17).
     * Es obligatoria: sin firma válida o con nonce distinto, la respuesta se rechaza siempre.
     * El cliente solo posee la clave pública, por lo que no puede fabricar respuestas firmadas.
     *
     * @throws LicenseSignatureException
     */
    private function verifyServerSignature(array $data, string $installationId, string $sentNonce): void
    {
        $returnedNonce = $data['nonce'] ?? null;
        if (! is_string($returnedNonce) || ! hash_equals($sentNonce, $returnedNonce)) {
            throw new LicenseSignatureException('Respuesta del servidor de licencias rechazada: nonce de desafío no coincide.');
        }

        $signatureHex = $data['signature_ed25519'] ?? null;
        if (! is_string($signatureHex) || $signatureHex === '') {
            throw new LicenseSignatureException('Respuesta del servidor de licencias rechazada: firma criptográfica ausente.');
        }

        $publicKeyHex = (string) config('app.license_ed25519_public_key', '');
        $publicKey = ctype_xdigit($publicKeyHex) ? hex2bin($publicKeyHex) : false;
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new LicenseSignatureException('Clave pública Ed25519 del servidor de licencias inválida o ausente.');
        }

        $signature = ctype_xdigit($signatureHex) ? hex2bin($signatureHex) : false;
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new LicenseSignatureException('Respuesta del servidor de licencias rechazada: firma criptográfica inválida.');
        }

        $canonical = self::buildCanonicalPayload($data, $installationId);
        if (! sodium_crypto_sign_verify_detached($signature, $canonical, $publicKey)) {
            throw new LicenseSignatureException('Respuesta del servidor de licencias rechazada: firma criptográfica inválida.');
        }
    }

    private function getInstallationId(): string
    {
        $id = $this->getSetting('installation_id');
        if ($id === null || trim((string) $id) === '') {
            $id = (string) Str::uuid();
            $this->setSetting('installation_id', $id);
        }

        return (string) $id;
    }

    private function getServerUrl(): string
    {
        $url = config('app.license_server_url') ?: env('LICENSE_SERVER_URL', 'https://pos-license-server-2jma.onrender.com');

        return rtrim((string) $url, '/');
    }

    /**
     * Aplica de manera uniforme los datos validados por el servidor de licencias (FN-01, L-08, L-09, L-18).
     */
    private function applyValidatedLicenseData(array $data, ?string $licenseKey = null): string
    {
        $plan = (string) ($data['plan'] ?? $data['plan_type'] ?? 'basic');
        $planMode = (string) ($data['plan_mode'] ?? $data['plan_type'] ?? 'saas');
        $isLifetime = $planMode === 'lifetime' ? '1' : '0';
        $businessType = (string) ($data['business_type'] ?? 'retail');
        $rawSecondary = is_array($data['secondary_business_types'] ?? null)
            ? $data['secondary_business_types']
            : [];
        $secondaryTypes = array_values(array_unique(array_filter(
            $rawSecondary,
            fn ($t) => is_string($t)
                && in_array($t, Rubro::VALID_VERTICAL_TYPES, true)
                && $t !== $businessType
        )));
        $effectiveVerticals = array_values(array_unique(array_merge([$businessType], $secondaryTypes)));

        $rawFeatures = is_array($data['features'] ?? null) ? $data['features'] : [];
        $features = $rawFeatures;

        // Failsafe local override: Si el servidor remoto de licencias es antiguo y no envía
        // las nuevas llaves, pero el plan es Premium/Pro, forzamos la habilitación local.
        $planLower = strtolower($plan);
        if (in_array($planLower, ['premium', 'pro'], true)) {
            $features['multi_caja'] = $features['multi_caja'] ?? true;
            $features['current_accounts'] = $features['current_accounts'] ?? true;
            $features['suppliers'] = $features['suppliers'] ?? true;
            $features['expenses'] = $features['expenses'] ?? true;
            $features['advanced_reports'] = $features['advanced_reports'] ?? true;
            $features['multiple_prices'] = $features['multiple_prices'] ?? true;
            $features['checks'] = $features['checks'] ?? $features['cheques'] ?? true;
            $features['cheques'] = $features['checks'];
            $features['predictive_alerts'] = $features['predictive_alerts'] ?? true;
            $features['multi_rubro'] = $features['multi_rubro'] ?? true;
            $features['ecommerce_sync'] = $features['ecommerce_sync'] ?? true;
            $features['quotes'] = $features['quotes'] ?? true;

            $isHardwareStore = in_array('hardware_store', $effectiveVerticals, true);
            if ($isHardwareStore) {
                $features['logistics'] = $features['logistics'] ?? true;
            } else {
                if (! isset($rawFeatures['logistics']) || $rawFeatures['logistics'] !== true) {
                    $features['logistics'] = false;
                }
            }
        } else {
            // Sincronizar alias checks <-> cheques si alguno viene definido
            if (isset($features['checks']) && ! isset($features['cheques'])) {
                $features['cheques'] = (bool) $features['checks'];
            } elseif (isset($features['cheques']) && ! isset($features['checks'])) {
                $features['checks'] = (bool) $features['cheques'];
            }
        }

        // Opción 1A: normalización uniforme de `production` (explícito) y `batch_expiration`
        // (nativo en Retail y Carnicería o cuando `production` está activo; apagado en otros rubros salvo override).
        $hasProduction = isset($rawFeatures['production'])
            && ($rawFeatures['production'] === true || $rawFeatures['production'] === 1);
        $features['production'] = $hasProduction;
        if (array_key_exists('batch_expiration', $rawFeatures)) {
            $features['batch_expiration'] = (
                $rawFeatures['batch_expiration'] === true
                || $rawFeatures['batch_expiration'] === 1
            ) || $hasProduction;
        } else {
            $features['batch_expiration'] = BusinessSetting::hasNativeBatchExpiration($businessType, $secondaryTypes) || $hasProduction;
        }

        $featuresJson = json_encode($features);

        if ($licenseKey !== null) {
            $this->setSetting('license_key', $licenseKey);
            $this->setSetting('license_api_key', $licenseKey);
        }

        $prevIsTrial = (string) ($this->getSetting('license_is_trial', '0') ?? '0');
        $this->setSetting('app_plan', $plan);
        $this->setSetting('license_plan_mode', $planMode);
        $this->setSetting('license_is_lifetime', $isLifetime);
        $isTrial = $planMode === 'lifetime'
            ? '0'
            : (array_key_exists('is_trial', $data)
                ? (($data['is_trial'] === true || $data['is_trial'] === 1 || $data['is_trial'] === '1') ? '1' : '0')
                : $prevIsTrial);
        $this->setSetting('license_is_trial', $isTrial);
        if ($prevIsTrial !== '1' && $isTrial === '1' && ! BusinessSetting::isDemoModeActive()) {
            $this->setSetting('demo_onboarding_dismissed', '0');
        }
        BusinessSetting::where('key', 'license_block_reason')->delete();
        $allowOta = array_key_exists('allow_ota_updates', $data)
            ? ($data['allow_ota_updates'] ? '1' : '0')
            : ($isLifetime === '1' ? '0' : '1');
        $this->setSetting('license_allow_ota_updates', $allowOta);
        $this->setSetting('license_ota_unlocked_until', $data['ota_unlocked_until'] ?? null);
        $this->setSetting('license_max_unlocked_version', $data['max_unlocked_version'] ?? null);
        $this->setSetting('license_business_type', $businessType);
        $this->setSetting('license_secondary_business_types', json_encode($secondaryTypes));
        $this->syncSystemRubro($businessType, $secondaryTypes);

        // L-08: Fecha de expiración real enviada por el servidor
        $this->setSetting('license_expires_at', $data['expires_at'] ?? $data['expiration_date'] ?? null);
        $this->setSetting('license_next_payment_at', $data['next_payment_at'] ?? null);
        $this->setSetting('license_manage_url', $data['manage_url'] ?? null);
        $this->setSetting('license_features_dict', $featuresJson);

        // L-18: Preservar el server_time oficial del servidor remoto cuando esté disponible
        $referenceTime = now()->toIso8601String();
        if (! empty($data['server_time']) && is_string($data['server_time'])) {
            try {
                $referenceTime = Carbon::parse($data['server_time'])->toIso8601String();
                $this->setSetting('license_server_time', $referenceTime);
            } catch (\Throwable $e) {
                $referenceTime = now()->toIso8601String();
            }
        }
        $this->setSetting('last_license_check', $referenceTime);
        $this->setSetting('license_last_sync', $referenceTime);

        // Re-anclar High-Water Mark y anclas de actividad tras respuesta válida del servidor
        // para permitir recuperación limpia si la PC tuvo la fecha adelantada accidentalmente.
        $serverMoment = Carbon::parse($referenceTime);
        $localNow = now();
        $anchoredHwm = abs($localNow->diffInMinutes($serverMoment, false)) <= 120
            ? $localNow->toIso8601String()
            : $serverMoment->toIso8601String();
        $this->setSetting('license_max_observed_at', $anchoredHwm);
        $this->setSetting('license_clock_anchor_sale_id', (string) ((int) DB::table('sales')->max('id')));
        $this->setSetting('license_clock_anchor_shift_id', (string) ((int) DB::table('cash_shifts')->max('id')));
        Cache::forget(self::DB_ACTIVITY_CACHE_KEY);

        // L-09: Guardar sello de integridad criptográfica local
        $seal = self::computeLocalIntegritySeal($plan, $planMode, $isLifetime, $featuresJson);
        $this->setSetting('license_integrity_hash', $seal);

        // LIC-08: Mantener license_allowed_addons sincronizado para clientes v1.8.5 en producción
        $enabledAddons = array_values(array_keys(array_filter($features, fn ($v) => (bool) $v)));
        $this->setSetting('license_allowed_addons', json_encode($enabledAddons));
        BusinessSetting::whereIn('key', ['license_addons', 'license_plan'])->delete();
        ReportCacheService::flush();

        return $plan;
    }

    /**
     * Marca la licencia local como bloqueada y actualiza su sello de integridad.
     */
    private function markLicenseBlocked(?string $reason = null): void
    {
        $this->setSetting('app_plan', 'blocked');
        if ($reason !== null) {
            $this->setSetting('license_block_reason', $reason);
        }
        BusinessSetting::where('key', 'license_plan')->delete();
        $planMode = (string) ($this->getSetting('license_plan_mode', 'saas') ?? 'saas');
        $isLifetime = (string) ($this->getSetting('license_is_lifetime', '0') ?? '0');
        $featuresJson = (string) ($this->getSetting('license_features_dict', '{}') ?? '{}');

        $seal = self::computeLocalIntegritySeal('blocked', $planMode, $isLifetime, $featuresJson);
        $this->setSetting('license_integrity_hash', $seal);
    }

    /**
     * Evalúa si el reloj del sistema fue atrasado respecto al High-Water Mark o actividad reciente.
     * Usa caché de 120s para evitar consultas MAX() repetidas en cada cobro.
     *
     * @param  array<string, mixed>  $settingsMap
     */
    public function evaluateClockRollback(array $settingsMap): bool
    {
        $threshold = now()->addMinutes(10);

        $maxObserved = $settingsMap['license_max_observed_at'] ?? null;
        if (! empty($maxObserved)) {
            try {
                if (Carbon::parse((string) $maxObserved)->greaterThan($threshold)) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }

        $lastCheck = $settingsMap['last_license_check'] ?? $settingsMap['license_last_sync'] ?? null;
        if (! empty($lastCheck)) {
            try {
                if (Carbon::parse((string) $lastCheck)->greaterThan(now()->addHours(2))) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }

        $anchorSaleId = (int) ($settingsMap['license_clock_anchor_sale_id'] ?? 0);
        $anchorShiftId = (int) ($settingsMap['license_clock_anchor_shift_id'] ?? 0);

        $dbMax = Cache::remember(self::DB_ACTIVITY_CACHE_KEY, 120, function () use ($anchorSaleId, $anchorShiftId): ?string {
            $maxSale = DB::table('sales')->where('id', '>', $anchorSaleId)->max('created_at');
            $maxShift = DB::table('cash_shifts')->where('id', '>', $anchorShiftId)->max('opened_at');

            $candidates = array_filter([$maxSale, $maxShift], fn ($v) => ! empty($v));
            if ($candidates === []) {
                return null;
            }

            $latest = null;
            foreach ($candidates as $raw) {
                try {
                    $parsed = Carbon::parse((string) $raw);
                    if ($latest === null || $parsed->greaterThan($latest)) {
                        $latest = $parsed;
                    }
                } catch (\Throwable) {
                }
            }

            return $latest?->toIso8601String();
        });

        if (! empty($dbMax)) {
            try {
                if (Carbon::parse($dbMax)->greaterThan($threshold)) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }

        return false;
    }

    /**
     * Registra un bloqueo remoto (401/403/404) diferenciando Demo vencida, SaaS vencido o suspensión.
     */
    private function applyRemoteRejectionBlock(array $respJson): string
    {
        if (array_key_exists('is_trial', $respJson)) {
            $this->setSetting(
                'license_is_trial',
                ($respJson['is_trial'] === true || $respJson['is_trial'] === 1 || $respJson['is_trial'] === '1') ? '1' : '0'
            );
        }

        $remoteStatus = (string) ($respJson['status'] ?? '');
        $isTrial = ((string) ($this->getSetting('license_is_trial', '0') ?? '0')) === '1';

        if ($remoteStatus === 'expired') {
            $expiresAt = ! empty($respJson['expires_at']) && is_string($respJson['expires_at'])
                ? $respJson['expires_at']
                : now()->subSecond()->toIso8601String();
            $this->setSetting('license_expires_at', $expiresAt);
            $reason = $isTrial ? self::BLOCK_REASON_TRIAL_EXPIRED : self::BLOCK_REASON_SUBSCRIPTION_EXPIRED;
            $this->markLicenseBlocked($reason);

            return $reason;
        }

        $this->markLicenseBlocked(self::BLOCK_REASON_SUSPENDED);

        return self::BLOCK_REASON_SUSPENDED;
    }

    /**
     * Sincronización silenciosa (Heartbeat) a ejecutar por el Cron Diario o en vivo por middleware.
     */
    public function syncHeartbeat(int $timeoutSeconds = 60, int $lockWaitSeconds = 0): void
    {
        $licenseKey = $this->getSetting('license_key') ?: $this->getSetting('license_api_key');
        if (! $licenseKey) {
            $this->setSetting('app_plan', 'basic'); // Sin clave = básico/restringido

            return;
        }
        $this->setSetting('license_key', $licenseKey);

        // F-LIC-02 / R3-LIC-03: Evitar estampida (Thundering Herd) de peticiones concurrentes hacia Render.
        // Si otra terminal LAN ya está sincronizando y se solicitó espera ($lockWaitSeconds > 0), aguardar.
        $lock = Cache::lock('pos_license_heartbeat_lock', 65);
        if ($lockWaitSeconds > 0) {
            try {
                if (! $lock->block($lockWaitSeconds)) {
                    return;
                }
            } catch (\Throwable) {
                return;
            }

            // Double-Checked Locking: Si otra caja acaba de refrescar la licencia mientras esperábamos, reutilizar estado.
            $recentCheck = $this->getSetting('last_license_check') ?: $this->getSetting('license_last_sync');
            $currentPlan = strtolower((string) ($this->getSetting('app_plan') ?? ''));
            if ($recentCheck && $currentPlan !== 'blocked') {
                try {
                    if (Carbon::parse($recentCheck)->diffInSeconds(now(), true) < 60) {
                        optional($lock)->release();

                        return;
                    }
                } catch (\Throwable) {
                }
            }
        } elseif (! $lock->get()) {
            return;
        }

        try {
            $installationId = $this->getInstallationId();
            $nonce = Str::random(32);
            $url = $this->getServerUrl().'/api/validate';

            try {
                $response = Http::timeout(max(5, $timeoutSeconds))->post($url, [
                    'license_key' => $licenseKey,
                    'mac_address' => $installationId,
                    'installation_id' => $installationId,
                    'nonce' => $nonce,
                ]);

                if ($response->successful()) {
                    $data = $response->json() ?? [];

                    try {
                        $this->verifyServerSignature($data, $installationId, $nonce);
                    } catch (LicenseSignatureException $e) {
                        // FINDING-LIC-01: una respuesta sin firma válida (spoofing por hosts o servidor
                        // mal configurado) jamás se aplica; se trata igual que una falla de red, por lo
                        // que un atacante no obtiene más que las 72 h de gracia de desconectar el cable.
                        Log::warning('Heartbeat de licencia: '.$e->getMessage());
                        $this->handleOfflineGracePeriod();

                        return;
                    }

                    $this->applyValidatedLicenseData($data);
                } elseif ($response->status() === 401 || $response->status() === 403 || $response->status() === 404) {
                    // 401/403/404: Licencia suspendida, expirada, revocada o inválida
                    $this->applyRemoteRejectionBlock($response->json() ?? []);
                    throw new \Exception('La licencia ha sido suspendida, revocada o es inválida.');
                } else {
                    // 500 u otros errores del servidor: Tratar como "Falla de Internet"
                    $this->handleOfflineGracePeriod();
                }
            } catch (ConnectionException $e) {
                // Timeout / Falla de red: Manejar Grace Period silenciosamente
                $this->handleOfflineGracePeriod();
            }
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Maneja el periodo de gracia de 72 horas si falla la conexión.
     */
    private function handleOfflineGracePeriod(): void
    {
        // L-09: Si la base de datos local fue manipulada (ej. forzando lifetime por SQL), bloquear de inmediato.
        if (! self::verifyLocalIntegrity()) {
            $this->markLicenseBlocked(self::BLOCK_REASON_SUSPENDED);

            return;
        }

        // Las licencias Lifetime legítimas nunca se bloquean por falta de conectividad.
        $planMode = $this->getSetting('license_plan_mode', 'saas');
        if ($planMode === 'lifetime') {
            return;
        }

        $settingsMap = BusinessSetting::whereIn('key', [
            'license_max_observed_at',
            'last_license_check',
            'license_last_sync',
            'license_clock_anchor_sale_id',
            'license_clock_anchor_shift_id',
            'license_is_trial',
            'license_expires_at',
        ])->pluck('value', 'key')->toArray();

        if ($this->evaluateClockRollback($settingsMap)) {
            $this->markLicenseBlocked(self::BLOCK_REASON_CLOCK_TAMPERED);

            return;
        }

        $isTrial = ((string) ($settingsMap['license_is_trial'] ?? '0')) === '1';

        // L-08: Si existe fecha de expiración contractual conocida y ya venció, bloquear.
        $expiresAt = $settingsMap['license_expires_at'] ?? null;
        if (! empty($expiresAt)) {
            try {
                if (Carbon::parse($expiresAt)->endOfDay()->isPast()) {
                    $this->markLicenseBlocked(
                        $isTrial ? self::BLOCK_REASON_TRIAL_EXPIRED : self::BLOCK_REASON_SUBSCRIPTION_EXPIRED
                    );

                    return;
                }
            } catch (\Throwable $e) {
                // Ignorar error de formato y evaluar last_license_check
            }
        }

        $lastCheck = $settingsMap['last_license_check'] ?? $settingsMap['license_last_sync'] ?? null;

        if (! $lastCheck) {
            $this->markLicenseBlocked(self::BLOCK_REASON_OFFLINE_GRACE);

            return;
        }

        $lastCheckDate = Carbon::parse($lastCheck);
        $hoursSinceLastCheck = $lastCheckDate->greaterThan(now()->addHours(2))
            ? 999
            : $lastCheckDate->diffInHours(now(), true);

        if ($hoursSinceLastCheck > 72) {
            // Grace period vencido — solo aplica a planes SaaS
            $this->markLicenseBlocked(self::BLOCK_REASON_OFFLINE_GRACE);
        }
    }

    /**
     * Sincronización Manual (Forzada). Arroja excepción si falla.
     */
    public function syncManualForce(): void
    {
        $licenseKey = $this->getSetting('license_key') ?: $this->getSetting('license_api_key');
        if (! $licenseKey) {
            throw new \Exception('No hay ninguna clave de licencia activa configurada para sincronizar.');
        }
        $this->setSetting('license_key', $licenseKey);

        // L-04: Evitar estampida de workers concurrentes hacia Render en cold-start
        $lock = Cache::lock('pos_license_sync_lock', 65);
        try {
            if (! $lock->block(15)) {
                throw new \Exception('Sincronización de licencia en curso. Reintente en unos segundos.');
            }
        } catch (LockTimeoutException) {
            throw new \Exception('Sincronización de licencia en curso. Reintente en unos segundos.');
        }

        try {
            $installationId = $this->getInstallationId();
            $nonce = Str::random(32);
            $url = $this->getServerUrl().'/api/validate';

            try {
                $response = Http::timeout(60)->post($url, [
                    'license_key' => $licenseKey,
                    'mac_address' => $installationId,
                    'installation_id' => $installationId,
                    'nonce' => $nonce,
                ]);

                if ($response->successful()) {
                    $data = $response->json() ?? [];
                    $this->verifyServerSignature($data, $installationId, $nonce);
                    $this->applyValidatedLicenseData($data);
                } elseif ($response->status() === 401 || $response->status() === 403 || $response->status() === 404) {
                    $reason = $this->applyRemoteRejectionBlock($response->json() ?? []);
                    $msg = match ($reason) {
                        self::BLOCK_REASON_TRIAL_EXPIRED => 'Tu período de prueba gratuita ha finalizado.',
                        self::BLOCK_REASON_SUBSCRIPTION_EXPIRED => 'La suscripción mensual ha expirado.',
                        default => 'La licencia ha sido suspendida, revocada o es inválida.',
                    };
                    throw new \Exception($msg);
                } else {
                    throw new \Exception('El servidor remoto de licencias no respondió correctamente (HTTP '.$response->status().').');
                }
            } catch (ConnectionException $e) {
                throw new \Exception('Error de red: No se pudo contactar al servidor de licencias. Verifique su conexión y vuelva a intentar.');
            }
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Activación manual forzada desde el Frontend de Flutter.
     * Retorna el nuevo plan o arroja una excepción si es inválida.
     */
    public function activateManual(string $licenseKey): string
    {
        $installationId = $this->getInstallationId();
        $nonce = Str::random(32);
        $url = $this->getServerUrl().'/api/validate';

        try {
            $response = Http::timeout(60)->post($url, [
                'license_key' => $licenseKey,
                'mac_address' => $installationId,
                'installation_id' => $installationId,
                'nonce' => $nonce,
            ]);

            if ($response->successful()) {
                $data = $response->json() ?? [];
                $this->verifyServerSignature($data, $installationId, $nonce);

                return $this->applyValidatedLicenseData($data, $licenseKey);
            }

            if ($response->status() === 403 || $response->status() === 401 || $response->status() === 404) {
                throw new \Exception('La clave de licencia es inválida o está en uso en otra sucursal.');
            }

            @file_put_contents(storage_path('logs/license_sync_error.html'), $response->body());
            throw new \Exception('URL: '.$url.' | Status: '.$response->status().' | Body: '.substr($response->body(), 0, 100));
        } catch (ConnectionException $e) {
            Log::error('Error de red al validar licencia: '.$e->getMessage());
            throw new \Exception('No se pudo conectar con el servidor de licencias. Detalle: '.$e->getMessage());
        }
    }
}
