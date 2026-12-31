<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Core\Contracts\SignalProviderInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'firebase_uid',
        'avatar',
        'accepted_privacy_at',
        'accepted_terms_at',
        'binance_api_key',
        'binance_secret_key',
        'binance_verified',
        'bot_active',
        'bot_mode',
        'risk_level',
        'binance_withdrawal_alert',
        'estimated_capital',
        'onboarding_completed_at',
        'trading_channel',
        'hyperliquid_wallet_address',
        'hyperliquid_agent_key',
        'hyperliquid_verified',
    ];

    /**
     * Canales de ejecución del trading en real disponibles.
     */
    public const CHANNEL_BINANCE = 'binance';

    public const CHANNEL_HYPERLIQUID = 'hyperliquid';

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [
        'current_position',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'accepted_privacy_at' => 'datetime',
            'accepted_terms_at' => 'datetime',
            'password' => 'hashed',
            'binance_api_key' => 'encrypted',
            'binance_secret_key' => 'encrypted',
            'binance_verified' => 'boolean',
            'hyperliquid_wallet_address' => 'encrypted',
            'hyperliquid_agent_key' => 'encrypted',
            'hyperliquid_verified' => 'boolean',
            'bot_active' => 'boolean',
            'binance_withdrawal_alert' => 'boolean',
            'estimated_capital' => 'decimal:2',
            'onboarding_completed_at' => 'datetime',
        ];
    }

    /**
     * Determina si el usuario es el administrador de la plataforma
     * (config 'app.admin_email'). Habilita el Gate 'admin'.
     */
    public function isAdmin(): bool
    {
        $adminEmail = config('app.admin_email');

        return is_string($adminEmail)
            && $adminEmail !== ''
            && strcasecmp($this->email, $adminEmail) === 0;
    }

    /**
     * Serie temporal de snapshots del balance consolidado (US03).
     */
    public function balanceSnapshots(): HasMany
    {
        return $this->hasMany(BalanceSnapshot::class);
    }

    /**
     * Historial de actividad del bot (US05).
     */
    public function botActivities(): HasMany
    {
        return $this->hasMany(BotActivity::class);
    }

    /**
     * Determina si el usuario ya completó el onboarding inicial.
     */
    public function hasCompletedOnboarding(): bool
    {
        return $this->onboarding_completed_at !== null;
    }

    /**
     * Determina si el usuario tiene una cuenta de Binance vinculada y verificada.
     */
    public function isBinanceLinked(): bool
    {
        return $this->binance_verified && ! empty($this->binance_api_key) && ! empty($this->binance_secret_key);
    }

    /**
     * Determina si el usuario tiene una wallet de Hyperliquid vinculada y verificada.
     */
    public function isHyperliquidLinked(): bool
    {
        return $this->hyperliquid_verified
            && ! empty($this->hyperliquid_wallet_address)
            && ! empty($this->hyperliquid_agent_key);
    }

    /**
     * Canal de ejecución activo del usuario ('binance' | 'hyperliquid').
     * Cualquier valor desconocido colapsa al canal por defecto (Binance).
     */
    public function tradingChannel(): string
    {
        return $this->trading_channel === self::CHANNEL_HYPERLIQUID
            ? self::CHANNEL_HYPERLIQUID
            : self::CHANNEL_BINANCE;
    }

    /**
     * Determina si el canal de ejecución ACTIVO del usuario está vinculado y
     * verificado. Es el requisito para activar el bot o el modo real (regla 14).
     */
    public function isBrokerLinked(): bool
    {
        return $this->tradingChannel() === self::CHANNEL_HYPERLIQUID
            ? $this->isHyperliquidLinked()
            : $this->isBinanceLinked();
    }

    /**
     * Credencial "clave" del canal activo: API Key en Binance, dirección de la
     * wallet principal en Hyperliquid. Ver BrokerInterface.
     */
    public function brokerApiKey(): ?string
    {
        return $this->tradingChannel() === self::CHANNEL_HYPERLIQUID
            ? $this->hyperliquid_wallet_address
            : $this->binance_api_key;
    }

    /**
     * Credencial "secreta" del canal activo: Secret Key en Binance, clave
     * privada de la API wallet (agente) en Hyperliquid.
     */
    public function brokerSecretKey(): ?string
    {
        return $this->tradingChannel() === self::CHANNEL_HYPERLIQUID
            ? $this->hyperliquid_agent_key
            : $this->binance_secret_key;
    }

    /**
     * Determina si el bot está activo.
     */
    public function hasActiveBot(): bool
    {
        return $this->bot_active;
    }

    /**
     * Accesor para obtener la posición actual del bot (Simulación vs Real).
     */
    public function getCurrentPositionAttribute(): string
    {
        if (! $this->bot_active) {
            return 'CLOSE';
        }

        if ($this->bot_mode === 'simulation') {
            $riskLevel = strtolower($this->risk_level);
            $apiPosition = Cache::get("signal:last_known_position:{$riskLevel}");
            if (! $apiPosition) {
                try {
                    $signalProvider = app(SignalProviderInterface::class);
                    $signal = $signalProvider->getCurrentSignal($riskLevel);
                    $apiPosition = strtoupper($signal['position'] ?? 'CLOSE');
                    Cache::put("signal:last_known_position:{$riskLevel}", $apiPosition);
                } catch (\Exception $e) {
                    $apiPosition = 'CLOSE';
                }
            }

            return $apiPosition;
        }

        return Cache::get("user:{$this->id}:real_position", 'CLOSE');
    }

    /**
     * Rendimiento no realizado (en %) de la posición en curso según el proveedor
     * de señales. Devuelve null si el bot está pausado o fuera de mercado, para
     * que la UI oculte el indicador en vez de mostrar un 0 % engañoso.
     */
    public function getCurrentSignalProfitAttribute(): ?float
    {
        if ($this->current_position === 'CLOSE') {
            return null;
        }

        $riskLevel = strtolower($this->risk_level ?? 'balanceado');
        $profit = Cache::get("signal:current_profit:{$riskLevel}");

        if ($profit === null) {
            try {
                $signal = app(SignalProviderInterface::class)->getCurrentSignal($riskLevel);
                $profit = (float) ($signal['profit'] ?? 0.0);
                Cache::put("signal:current_profit:{$riskLevel}", $profit);
            } catch (\Exception $e) {
                return null;
            }
        }

        return (float) $profit;
    }

    public function botPauseMessage(): ?string
    {
        if ($this->bot_active || $this->bot_mode !== 'real' ||
            Cache::get("user:{$this->id}:rejected_channel") !== $this->tradingChannel()) {
            return null;
        }

        return $this->tradingChannel() === self::CHANNEL_HYPERLIQUID
            ? 'Pausa automática. Revisa la autorización de tu API wallet en Hyperliquid y comprueba las posiciones abiertas antes de reactivar.'
            : 'Pausa automática. Revisa las claves de Binance y comprueba las posiciones abiertas antes de reactivar.';
    }
}
