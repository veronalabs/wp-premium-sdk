<?php

namespace VeronaLabs\WpPremiumSdk\License;

use Exception;
use RuntimeException;
use VeronaLabs\WpPremiumSdk\Encryption\EncryptorInterface;
use VeronaLabs\WpPremiumSdk\Http\ApiClient;
use VeronaLabs\WpPremiumSdk\Http\ApiException;
use VeronaLabs\WpPremiumSdk\Store\PremiumStore;
use VeronaLabs\WpPremiumSdk\Support\Request;

/**
 * Stateful orchestrator for license activation/validation/deactivation.
 *
 * License data lives in the 'license' section of the plugin's shared option row
 * via PremiumStore. The raw license key is encrypted at rest through the
 * EncryptorInterface implementation the plugin supplies.
 */
class LicenseManager
{
    /** Warn when a license expires within this many days. */
    public const EXPIRY_WARNING_DAYS = 14;

    /** Seconds the license page waits between two checks with Nexus. */
    public const MIN_REFRESH_INTERVAL = 60;

    /** The longest `Retry-After` wait honoured, in seconds. */
    public const MAX_RETRY_WAIT = 86400;

    private const SECONDS_PER_DAY = 86400;

    /** The stored status Nexus sends for a cancelled license; classify() reports it as disabled. */
    private const STATUS_CANCELLED = 'cancelled';

    /** The renewal state Nexus sends when the last renewal charge failed. */
    private const RENEWAL_PAYMENT_FAILED = 'payment_failed';

    private LicenseClient $client;
    private PremiumStore $store;
    private EncryptorInterface $encryptor;
    private ?KeySource $keySource;

    /** @var array<int, callable> Called after every successful activation. */
    private array $activatedCallbacks = [];

    /**
     * @param  KeySource|null  $keySource  Says whether a wp-config constant or the
     *                                     network admin manages the key; without it
     *                                     every key is entered on the license page.
     */
    public function __construct(LicenseClient $client, PremiumStore $store, EncryptorInterface $encryptor, ?KeySource $keySource = null)
    {
        $this->client = $client;
        $this->store = $store;
        $this->encryptor = $encryptor;
        $this->keySource = $keySource;
    }

    /**
     * Activate a license key on this site.
     *
     * The domain it is activated on is stored as `activated_domain`, so a later
     * change of address (a staging clone, a move) shows up in domainChange().
     *
     * @param  string  $source  Where the key came from: KeySource::MANUAL (the license
     *                          page or account sign-in), KeySource::CONSTANT or
     *                          KeySource::NETWORK. A manual key is refused with
     *                          `key_from_constant` / `network_managed` while the key
     *                          is managed elsewhere.
     *
     * @throws Exception
     *
     * @return array<string, mixed> Public-safe license data
     */
    public function activate(string $licenseKey, string $source = KeySource::MANUAL): array
    {
        if ($source === KeySource::MANUAL) {
            $this->refuseWhenManaged();
        }

        $domain = Request::currentDomain();

        $activateResponse = $this->client->activate($licenseKey, $domain, home_url());

        try {
            $validateResponse = $this->client->validate($licenseKey, $domain);
        } catch (Exception $e) {
            $validateResponse = [];
        }

        $licenseData = $this->mapApiResponse($activateResponse, $licenseKey, $validateResponse);
        $licenseData['source'] = $source;
        $licenseData['activated_domain'] = Request::normaliseDomain($domain);

        // Generic veto seam: a host plugin can block activation (e.g. a license
        // tier lower than the installed build) by returning a non-empty error
        // string. Nexus already created the DomainActivation in client->activate()
        // above, so roll it back before throwing to avoid orphaning the slot, and
        // report whether that worked so the host can warn when it did not.
        //
        // Every plugin built on the SDK shares a site, so the gate is scoped to the
        // product: `wp_premium_sdk/{product_slug}/activation_gate`. The shared
        // `wp_premium_sdk/activation_gate` still runs, now told the product slug as
        // a third argument; it is deprecated and goes in a later release. Each runs
        // on its own with null as the first argument (the shared one's old
        // contract), so an old shared callback that returns null cannot cancel a
        // scoped veto: a veto from either one wins, the scoped error first.
        $productSlug = $this->client->productSlug();
        $scopedError = apply_filters('wp_premium_sdk/'.$productSlug.'/activation_gate', null, $licenseData, $productSlug);
        $sharedError = apply_filters('wp_premium_sdk/activation_gate', null, $licenseData, $productSlug);
        $gateError = is_string($scopedError) && $scopedError !== '' ? $scopedError : $sharedError;
        if (is_string($gateError) && $gateError !== '') {
            $rollback = $this->releaseSeat($licenseKey, $domain);

            throw new ActivationVetoedException($gateError, $rollback['removed_remotely'], $rollback['error_code']);
        }

        $this->store->set('license', $licenseData);

        foreach ($this->activatedCallbacks as $callback) {
            $callback();
        }

        return $this->publicData($licenseData);
    }

    /**
     * Activate `$licenseKey` in place of the key this site holds now: activate the
     * new key first, and only once that worked, release the old key's seat on this
     * domain. A failed or vetoed activation throws and leaves the old license as it
     * was.
     *
     * `released` is null when there was nothing to release (no key stored, the same
     * license — same `license_id`, or the same key in any case, as Nexus matches
     * keys — or a stored key that can no longer be read), else whether Nexus took the
     * old seat back and, if not, why — so the host can say the seat is still taken.
     *
     * @throws Exception
     *
     * @return array{license: array<string, mixed>, released: array{removed_remotely: bool, error_code: string|null}|null}
     */
    public function replaceKey(string $licenseKey, string $source = KeySource::MANUAL): array
    {
        $previousKey = $this->getLicenseKey();
        $previous = $this->store->get('license');
        $previousId = is_array($previous) ? ($previous['license_id'] ?? null) : null;

        $license = $this->activate($licenseKey, $source);

        $released = null;

        if ($previousKey !== null && ! $this->isSameLicense($previousKey, $previousId, $licenseKey, $license['license_id'] ?? null)) {
            $released = $this->releaseSeat($previousKey, Request::currentDomain());
        }

        return ['license' => $license, 'released' => $released];
    }

    /**
     * Activate the stored key again on this site's current domain: the way back
     * after the owner removed this site in their account (`not_activated_here`),
     * without the browser ever needing the key.
     *
     * The key is stored as entered on the license page (KeySource::MANUAL), not
     * with the source it was stored under before: a key once read from a wp-config
     * constant that has since been deleted must not come back as `constant` and lock
     * the license page. While a constant or the network admin does manage the key,
     * this is refused like any manual activation.
     *
     * @throws LicenseActionException `not_activated` when no key is stored,
     *                                `key_unreadable` when it no longer decrypts,
     *                                `key_from_constant` / `network_managed` when
     *                                the key is managed elsewhere.
     * @throws Exception When Nexus refuses the activation.
     *
     * @return array<string, mixed> Public-safe license data
     */
    public function reactivate(): array
    {
        $this->refuseWhenManaged();

        if (! $this->isActivated()) {
            throw new LicenseActionException(LicenseErrorCode::NOT_ACTIVATED, 'No license key is stored on this site.');
        }

        $licenseKey = $this->getLicenseKey();

        if ($licenseKey === null) {
            throw new LicenseActionException(LicenseErrorCode::KEY_UNREADABLE, 'The stored license key can no longer be read. Enter it again.');
        }

        return $this->activate($licenseKey, KeySource::MANUAL);
    }

    /**
     * Whether two keys are the same license. Nexus matches keys without regard to
     * case, so `abcd-1234` and `ABCD-1234` are one license and releasing the "old"
     * one would release the seat just activated. The license id decides when both
     * are known; otherwise the keys are compared trimmed and case-insensitively.
     *
     * @param  mixed  $oldId
     * @param  mixed  $newId
     */
    private function isSameLicense(string $oldKey, $oldId, string $newKey, $newId): bool
    {
        if ($oldId !== null && $oldId !== '' && $newId !== null && $newId !== '') {
            return (string) $oldId === (string) $newId;
        }

        return strcasecmp(trim($oldKey), trim($newKey)) === 0;
    }

    /**
     * Run `$callback` after every successful activation, whichever way the key came
     * in. The provider uses it to end an account sign-in once a license is active.
     */
    public function onActivated(callable $callback): void
    {
        $this->activatedCallbacks[] = $callback;
    }

    /**
     * Deactivate the current license against the API and clear local data.
     *
     * The local license is always removed — the user asked for it — but the result
     * says whether Nexus heard about it. When `removed_remotely` is false the seat is
     * still taken on the account and `error_code` says why (e.g. network_error), so
     * the host can tell the user to remove the site from their account.
     *
     * With nothing stored there is no seat to release, so that reports success.
     *
     * @param  int  $timeout  Seconds to wait for Nexus; uninstall passes a short one.
     * @return array{removed_remotely: bool, error_code: string|null}
     */
    public function deactivate(int $timeout = ApiClient::DEFAULT_TIMEOUT): array
    {
        $result = ['removed_remotely' => true, 'error_code' => null];

        if ($this->isActivated()) {
            $licenseKey = $this->getLicenseKey();

            $result = $licenseKey
                ? $this->releaseSeat($licenseKey, Request::currentDomain(), $timeout)
                : ['removed_remotely' => false, 'error_code' => LicenseErrorCode::INVALID_KEY];
        }

        $this->store->delete('license');

        return $result;
    }

    /**
     * Release another site's seat on this license (the license page's "Remove"),
     * then refresh the stored license so the site list reflects it.
     *
     * This site is refused: removing it means removing the license here, which is
     * what deactivate() is for.
     *
     * @throws Exception When no license is stored, the domain is this site, or Nexus
     *                   refuses (an ApiException carrying the error code).
     *
     * @return array<int, array<string, mixed>> The refreshed site list (see listSites()).
     */
    public function removeSite(string $domain): array
    {
        $licenseKey = $this->getLicenseKey();

        if (! $licenseKey) {
            throw new RuntimeException('No license is activated on this site.');
        }

        if ($this->isThisSite($domain)) {
            throw new RuntimeException('This site cannot be removed from here; deactivate the license instead.');
        }

        $this->client->deactivate($licenseKey, $domain);
        $this->refreshSites();

        return $this->listSites();
    }

    /**
     * Ask Nexus for the current site list, validating with this site's domain —
     * Nexus only sends `sites` and `buyer` to a domain that holds an activation
     * on the license (a domain-less refreshStatus() gets them as null).
     *
     * A failure changes nothing: the cached list stays and the license state is
     * left to refreshStatus(), so opening the site list can never lock a site out.
     *
     * Except `domain_not_allowed`. That is Nexus saying this site holds no seat —
     * the owner removed it in their account — and this is the only call a scheduled
     * refresh makes with this site's domain, so dropping it left the site active for
     * good (#53). It is stored the way validate() stores it: the status stays and
     * `site.active` becomes false. Transport errors and every other error reply are
     * still ignored.
     *
     * @return bool Whether a fresh site list was stored. False for
     *              `domain_not_allowed` too: Nexus sends no list with it.
     */
    public function refreshSites(): bool
    {
        $licenseKey = $this->getLicenseKey();

        if (! $licenseKey) {
            return false;
        }

        $existing = $this->store->get('license');

        try {
            $response = $this->client->validate($licenseKey, Request::currentDomain());
        } catch (Exception $e) {
            if ($e instanceof ApiException
                && $e->getErrorCode() === LicenseErrorCode::DOMAIN_NOT_ALLOWED
                && $this->refreshStillApplies($existing)) {
                $this->recordFailedCheck($e, $licenseKey);
            }

            return false;
        }

        if (! $this->refreshStillApplies($existing)) {
            return false;
        }

        $licenseData = $this->mapApiResponse($response, $licenseKey, null, $this->store->get('license'));
        $license = $response['license'] ?? $response['license_details'] ?? $response;
        $siteRaw = $license['site'] ?? $response['site'] ?? null;

        // A successful validation made with this domain proves it holds an
        // activation, even when an older Nexus response omits the `site` block.
        if (! is_array($siteRaw)) {
            $site = is_array($licenseData['site'] ?? null) ? $licenseData['site'] : ['is_counted' => null];
            $licenseData['site'] = ['active' => true] + $site;
        }

        $this->store->set('license', $this->withActivatedDomain($licenseData));

        return true;
    }

    /**
     * The sites on this license, as Nexus last reported them, each flagged with
     * `this_site`. Empty when the server has not sent a list (older Nexus). Reads
     * the cache only; call refreshSites() first for a fresh list.
     *
     * Each entry: id, domain, site_url, is_counted, activated_at, last_check_at,
     * this_site.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSites(): array
    {
        $sites = $this->store->get('license')['sites'] ?? [];

        if (! is_array($sites)) {
            return [];
        }

        $list = [];

        foreach ($sites as $site) {
            if (! is_array($site)) {
                continue;
            }

            $site['this_site'] = $this->isThisSite((string) ($site['domain'] ?? ''));
            $list[] = $site;
        }

        return $list;
    }

    /**
     * Whether a domain (in any spelling Nexus or a user might use) is this site.
     */
    public function isThisSite(string $domain): bool
    {
        $here = Request::normaliseDomain(Request::currentDomain());

        return $here !== '' && Request::normaliseDomain($domain) === $here;
    }

    /**
     * Re-validate against the API and refresh local state.
     */
    public function validate(): bool
    {
        $licenseKey = $this->getLicenseKey();

        if (! $licenseKey) {
            return false;
        }

        $domain = Request::currentDomain();

        try {
            $response = $this->client->validate($licenseKey, $domain);

            $existing = $this->store->get('license');
            $licenseData = $this->withActivatedDomain($this->mapApiResponse($response, $licenseKey, null, $existing));
            $this->store->set('license', $licenseData);

            return ($licenseData['status'] ?? '') === 'active';
        } catch (Exception $e) {
            $this->recordFailedCheck($e, $licenseKey);

            return false;
        }
    }

    /**
     * Refresh the cached license status (status, expiry, features) from the
     * server, WITHOUT the domain-activation check, so a server-side renewal or
     * revocation is reflected on the next dashboard load.
     *
     * A refusal is stored like any other answer: when Nexus says the key is
     * expired, suspended, revoked, disabled, unknown or for another product, the
     * stored license says so too, and isValid() stops passing. Only a failure that
     * says nothing about the license — network down, server broken, unreadable
     * reply, rate limited — keeps the cached license, so a blip never locks out a
     * paying site.
     *
     * Nothing is asked while a rate limit from Nexus runs (see retryAt()), however
     * the call is made. With `$minInterval`, nothing is asked either when the last
     * check, answered or not, was less than that many seconds ago; the license
     * page's `get_status` passes MIN_REFRESH_INTERVAL.
     *
     * @return bool Whether Nexus was asked and answered (a refusal counts), so the
     *              stored license is fresh.
     */
    public function refreshStatus(int $minInterval = 0): bool
    {
        $licenseKey = $this->getLicenseKey();

        if (! $licenseKey || $this->retryAt() !== null) {
            return false;
        }

        $existing = $this->store->get('license');

        if ($minInterval > 0 && time() - (int) ($existing['last_validated_at'] ?? 0) < $minInterval) {
            return false;
        }

        try {
            $response = $this->client->validate($licenseKey, '');
        } catch (Exception $e) {
            return $this->refreshStillApplies($existing) && $this->recordFailedCheck($e, $licenseKey);
        }

        if (! $this->refreshStillApplies($existing)) {
            return false;
        }

        $current = $this->store->get('license');
        $this->store->set('license', $this->mapApiResponse($response, $licenseKey, null, $current, true));

        return true;
    }

    /**
     * Ignore stale replies, including a key replacement within the same second.
     *
     * @param  array<string, mixed>  $before
     */
    private function refreshStillApplies(array $before): bool
    {
        $this->store->reload();
        $current = $this->store->get('license');

        return $current !== null
            && ($current['activated_at'] ?? null) === ($before['activated_at'] ?? null)
            && ($current['license_key'] ?? null) === ($before['license_key'] ?? null);
    }

    /**
     * When Nexus rate limited the last check with a `Retry-After`, the time it asked
     * us to wait until; refreshStatus() does not ask before then. Null otherwise.
     */
    public function retryAt(): ?int
    {
        $retryAt = (int) ($this->store->get('license')['retry_at'] ?? 0);

        return $retryAt > time() ? $retryAt : null;
    }

    public function isActivated(): bool
    {
        $data = $this->store->get('license');

        return ! empty($data) && ! empty($data['license_key']);
    }

    /**
     * Active, not expired, activated on this site, and the stored key can still be
     * read: a key that no longer decrypts (see classify()'s `key_unreadable`) can
     * neither update nor validate, so it is not valid.
     */
    public function isValid(): bool
    {
        return self::isValidLicenseData($this->store->get('license')) && $this->getLicenseKey() !== null;
    }

    /**
     * Whether a stored license section (this site's, or another site's read from
     * its own row) holds a key, is active, has not expired, and is activated on
     * that site. A copy on a domain Nexus does not know (`site.active` false, a
     * staging clone) is not valid, so it gets no updates until it is activated.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function isValidLicenseData(?array $data): bool
    {
        if (empty($data) || empty($data['license_key'])) {
            return false;
        }

        if (($data['status'] ?? '') !== 'active') {
            return false;
        }

        if (is_array($data['site'] ?? null) && ($data['site']['active'] ?? null) === false) {
            return false;
        }

        if (! empty($data['expires_at'])) {
            $expiresAt = strtotime($data['expires_at']);

            if ($expiresAt && $expiresAt < time()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Classify the stored license into a single canonical state code, applying
     * notice precedence and the expiry-warning threshold. Language-neutral: the
     * host plugin maps the returned code to a translatable message under its own
     * text domain (see LicenseErrorCode and docs/nexus-license-error-codes.md).
     *
     * A cancelled license (status `cancelled`) and any license stored with error
     * code `key_disabled` classify as disabled.
     *
     * Precedence (highest first): key_unreadable > suspended/revoked/disabled >
     * expired > over_limit > not_activated_here > expiring_soon > not_activated >
     * active. An unrecognized stored status falls through to "invalid". An empty
     * expires_at is a lifetime license — never expiring or expired.
     *
     * key_unreadable means a key is stored but no longer decrypts (the salts
     * changed, or the fallback cipher key was lost): the host asks for the key
     * again. not_activated_here means Nexus said this domain holds no activation
     * (`site.active` false, e.g. a staging clone) while the license itself is fine.
     *
     * over_limit means more sites are activated than the license allows
     * (activation_count > max_activations; max 0 is unlimited). Using exactly the
     * seats paid for, this site among them, is not over the limit. When Nexus
     * reports this site's own seat (`site.is_counted` / `site.active`), that wins:
     * a site that uses no seat is never over the limit, and a site without an
     * activation here (`site.active` false) is `not_activated_here` even when every
     * seat is taken; only more activations than seats is over the limit there.
     *
     * A subscription that renews on its own (`renewal.auto_renews` true, not
     * cancelled, last charge not failed) is never `expiring_soon`: the card on file
     * will be charged, so there is nothing for the owner to do.
     *
     * `days_remaining` is ceil((expires_at - now) / day): null when there is no
     * expiry, <= 0 once expired, otherwise the whole days left.
     *
     * To judge another stored license (another site's row, the network's license),
     * use classifyLicense(); this method calls it for the current row.
     *
     * @return array{code: string, days_remaining: int|null, raw_status: string}
     */
    public function classify(): array
    {
        $data = $this->store->get('license');

        if (! empty($data['license_key']) && $this->getLicenseKey() === null) {
            return [
                'code' => LicenseErrorCode::KEY_UNREADABLE,
                'days_remaining' => null,
                'raw_status' => (string) ($data['status'] ?? ''),
            ];
        }

        return self::classifyLicense(is_array($data) ? $data : []);
    }

    /**
     * classify() for any stored license section, not only this site's: another
     * site's row, or the network's license read from a subsite's row. Same
     * precedence, same shape, same codes, so a host never copies the order.
     *
     * It reads only the array it is given: `status`, `error_code`, `expires_at`,
     * `max_activations`, `activation_count`, `renewal` and, when present, the
     * site-only `site` block ({active, is_counted}) of the row it came from. Leave
     * `site` out to judge the license as a whole. It cannot see whether the key
     * still decrypts, so it never returns `key_unreadable`; classify() checks that
     * for this site first.
     *
     * A section with no `license_key` is `not_activated`.
     *
     * @param  array<string, mixed>  $license  A stored license section.
     * @param  int|null  $now  The time to judge it at (Unix seconds); now when null.
     *
     * @return array{code: string, days_remaining: int|null, raw_status: string}
     */
    public static function classifyLicense(array $license, ?int $now = null): array
    {
        if (empty($license['license_key'])) {
            return [
                'code' => LicenseErrorCode::NOT_ACTIVATED,
                'days_remaining' => null,
                'raw_status' => '',
            ];
        }

        $now = $now ?? time();
        $rawStatus = (string) ($license['status'] ?? '');
        $expiresAt = (string) ($license['expires_at'] ?? '');
        $maxActivations = (int) ($license['max_activations'] ?? 0);
        $activationCount = (int) ($license['activation_count'] ?? 0);

        $daysRemaining = null;
        $expiredByDate = false;

        if ($expiresAt !== '') {
            $expiresTs = strtotime($expiresAt);

            if ($expiresTs !== false) {
                $diff = $expiresTs - $now;
                $daysRemaining = (int) ceil($diff / self::SECONDS_PER_DAY);
                $expiredByDate = $diff <= 0;
            }
        }

        $site = is_array($license['site'] ?? null) ? $license['site'] : [];
        $renewal = is_array($license['renewal'] ?? null) ? $license['renewal'] : [];

        return [
            'code' => self::resolveStateCode(
                $rawStatus,
                $expiredByDate,
                $daysRemaining,
                self::isOverLimit($maxActivations, $activationCount, $site),
                ($site['active'] ?? null) === false,
                (string) ($license['error_code'] ?? ''),
                self::renewsItself($renewal)
            ),
            'days_remaining' => $daysRemaining,
            'raw_status' => $rawStatus,
        ];
    }

    /**
     * Whether Nexus's renewal block says the subscription will renew without the
     * owner: `auto_renews` true (a card to charge), not cancelled (neither
     * `subscription_status: cancelled` nor `cancel_at_period_end`), and the last
     * charge did not fail (`state: payment_failed`). Such a license is not about
     * to end, so it is not `expiring_soon`.
     *
     * @param  array<string, mixed>  $renewal
     */
    private static function renewsItself(array $renewal): bool
    {
        if (($renewal['auto_renews'] ?? false) !== true) {
            return false;
        }

        if (($renewal['subscription_status'] ?? '') === self::STATUS_CANCELLED || ! empty($renewal['cancel_at_period_end'])) {
            return false;
        }

        return ($renewal['state'] ?? '') !== self::RENEWAL_PAYMENT_FAILED;
    }

    /**
     * Apply notice precedence to the stored license signals and return the
     * single winning state code.
     */
    private static function resolveStateCode(string $rawStatus, bool $expiredByDate, ?int $daysRemaining, bool $overLimit, bool $notActivatedHere = false, string $errorCode = '', bool $renewsItself = false): string
    {
        // 1. Account-level holds — different action (contact support), so they
        //    outrank everything else.
        if ($rawStatus === LicenseErrorCode::SUSPENDED) {
            return LicenseErrorCode::SUSPENDED;
        }

        if ($rawStatus === LicenseErrorCode::REVOKED) {
            return LicenseErrorCode::REVOKED;
        }

        // Nexus refuses a cancelled, disabled or blocked key with `key_disabled`,
        // and a cancelled one keeps its own status; all of them read as disabled.
        if ($rawStatus === LicenseErrorCode::DISABLED || $rawStatus === self::STATUS_CANCELLED || $errorCode === LicenseErrorCode::KEY_DISABLED) {
            return LicenseErrorCode::DISABLED;
        }

        // 2. Past expiry, whether reported by status or computed from the date.
        //    Renewing is the fix, and freeing a seat would not help.
        if ($rawStatus === LicenseErrorCode::EXPIRED || $expiredByDate) {
            return LicenseErrorCode::EXPIRED;
        }

        // 3. More sites than seats — manage activations.
        if ($overLimit) {
            return LicenseErrorCode::OVER_LIMIT;
        }

        // 4. The license is fine, but this domain holds no activation on it —
        //    activate here or move the license.
        if ($notActivatedHere && ($rawStatus === LicenseErrorCode::ACTIVE || $rawStatus === '')) {
            return LicenseErrorCode::NOT_ACTIVATED_HERE;
        }

        // 5. Approaching expiry — unless the subscription renews on its own, when
        //    there is nothing for the owner to do.
        if (! $renewsItself && $daysRemaining !== null && $daysRemaining > 0 && $daysRemaining <= self::EXPIRY_WARNING_DAYS) {
            return LicenseErrorCode::EXPIRING_SOON;
        }

        // 6. Healthy — an activated license with no explicit status defaults to active.
        if ($rawStatus === LicenseErrorCode::ACTIVE || $rawStatus === '') {
            return LicenseErrorCode::ACTIVE;
        }

        // 7. Stored status present but unrecognized — safe catch-all.
        return LicenseErrorCode::INVALID;
    }

    /**
     * Whether the license has more sites than it allows, from this site's view.
     *
     * @param  array<string, mixed>  $site  Nexus's `site` block ({active, is_counted}), or empty.
     */
    private static function isOverLimit(int $maxActivations, int $activationCount, array $site): bool
    {
        if ($maxActivations <= 0) {
            return false;
        }

        // A development site (staging.*, *.local …) uses no seat, so it cannot be over.
        if (array_key_exists('is_counted', $site) && $site['is_counted'] === false) {
            return false;
        }

        // Not activated here: this site is not one of the counted ones, so a full
        // license (1 of 1) is not over its limit from here — classify() says
        // not_activated_here. Only more sites than seats is.
        if (array_key_exists('active', $site) && $site['active'] === false) {
            return $activationCount > $maxActivations;
        }

        // Activated here (or Nexus did not say): this site is one of the counted ones.
        return $activationCount > $maxActivations;
    }

    /**
     * Where the stored key came from (KeySource::MANUAL, CONSTANT or NETWORK), or
     * null when no license is stored. Licenses stored before this was tracked are
     * `manual`.
     */
    public function getSource(): ?string
    {
        if (! $this->isActivated()) {
            return null;
        }

        $source = (string) ($this->store->get('license')['source'] ?? '');

        return $source !== '' ? $source : KeySource::MANUAL;
    }

    /**
     * Record a new source for the stored key without asking Nexus — when the key on
     * file turns out to be the one a constant or the network now provides.
     */
    public function setSource(string $source): void
    {
        $data = $this->store->get('license');

        if (! $data) {
            return;
        }

        $data['source'] = $source;
        $this->store->set('license', $data);
    }

    /**
     * The domain the license was activated on and this site's domain now, when they
     * differ: a staging copy cloned from production, or a site moved to a new address.
     * Both are normalised (Request::normaliseDomain()). Null when they match, when no
     * license is stored, or when the license predates `activated_domain` and Nexus has
     * not yet confirmed this domain.
     *
     * @return array{was: string, now: string}|null
     */
    public function domainChange(): ?array
    {
        $was = (string) ($this->store->get('license')['activated_domain'] ?? '');

        if ($was === '' || ! $this->isActivated()) {
            return null;
        }

        $now = Request::normaliseDomain(Request::currentDomain());

        return $now !== '' && $now !== $was ? ['was' => $was, 'now' => $now] : null;
    }

    /**
     * Move the license to this site's current domain: activate it here first, and
     * only once that worked, release the seat the old domain holds.
     *
     * Whether this domain uses a seat is Nexus's call (`site.is_counted` in the
     * activate reply); the SDK does not guess from the name. By default the old
     * domain is released only when the new one is counted: a development copy
     * (staging.*, *.local …) uses no seat, and releasing production for it would
     * cut production off. `$releaseOld` true or false overrides that.
     *
     * @throws Exception When there is nothing to move (`domain_unchanged`), the key
     *                   is managed elsewhere, or the activation fails — in which case
     *                   nothing has changed and the old domain keeps its seat.
     *
     * @return array{
     *     activated: array{domain: string, is_counted: bool|null},
     *     released: array{domain: string, attempted: bool, removed_remotely: bool, error_code: string|null},
     *     license: array<string, mixed>
     * }
     */
    public function moveLicense(?bool $releaseOld = null): array
    {
        $change = $this->domainChange();
        $licenseKey = $this->getLicenseKey();

        if ($change === null || ! $licenseKey) {
            throw new LicenseActionException(LicenseErrorCode::DOMAIN_UNCHANGED, 'The license is already registered to this site.');
        }

        $license = $this->activate($licenseKey, $this->getSource() ?? KeySource::MANUAL);

        $site = $this->store->get('license')['site'] ?? null;
        $isCounted = is_array($site) && isset($site['is_counted']) ? (bool) $site['is_counted'] : null;

        $released = ['domain' => $change['was'], 'attempted' => false, 'removed_remotely' => false, 'error_code' => null];

        if ($releaseOld ?? ($isCounted !== false)) {
            $released = ['domain' => $change['was'], 'attempted' => true] + $this->releaseSeat($licenseKey, $change['was']);
        }

        return [
            'activated' => ['domain' => $change['now'], 'is_counted' => $isCounted],
            'released' => $released,
            'license' => $license,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLicenseData(): ?array
    {
        $data = $this->store->get('license');

        return $data ? $this->publicData($data) : null;
    }

    /**
     * @return array<int, string>
     */
    public function getFeatures(): array
    {
        return $this->store->get('license')['features'] ?? [];
    }

    /**
     * The cached renewal offer block emitted by Nexus (state, days_remaining,
     * renew_url with coupon pre-applied, offer, subscription_status), or null
     * when the license has no renewal concept or none has been cached yet.
     * Read-only cache access — the notice and refresh consumers never hit the
     * network for this.
     *
     * @return array<string, mixed>|null
     */
    public function getRenewal(): ?array
    {
        return self::withoutExpiredOffer($this->store->get('license')['renewal'] ?? null, time());
    }

    /**
     * The renewal block without its `offer` once the coupon's own `expires_at` has
     * passed, so a coupon carried forward from an older answer is never shown after
     * it stops working. An offer with no (or an unreadable) date is kept; so is the
     * rest of the block.
     *
     * @param  mixed  $renewal
     * @return array<string, mixed>|null
     */
    private static function withoutExpiredOffer($renewal, int $now): ?array
    {
        if (! is_array($renewal)) {
            return null;
        }

        $expiresAt = is_array($renewal['offer'] ?? null) ? (string) ($renewal['offer']['expires_at'] ?? '') : '';
        $expiresTs = $expiresAt !== '' ? strtotime($expiresAt) : false;

        if ($expiresTs !== false && $expiresTs <= $now) {
            $renewal['offer'] = null;
        }

        return $renewal;
    }

    public function hasFeature(string $slug): bool
    {
        $features = $this->getFeatures();

        // A lone '*' (build-time "all modules" wildcard) entitles every module.
        return in_array('*', $features, true) || in_array($slug, $features, true);
    }

    /**
     * The licensed tier slug (e.g. 'basic', 'pro', 'elite') as reported by
     * Nexus, or null when unknown. Drives tier display and build reconciliation
     * on the host side.
     */
    public function getTier(): ?string
    {
        $tier = $this->store->get('license')['tier_slug'] ?? '';

        return $tier !== '' ? $tier : null;
    }

    public function getLicenseKey(): ?string
    {
        $data = $this->store->get('license');

        if (empty($data['license_key'])) {
            return null;
        }

        return $this->encryptor->decrypt($data['license_key']);
    }

    /**
     * @param  array<string, mixed>|null  $supplementary
     * @param  array<string, mixed>|null  $existing
     *
     * @return array<string, mixed>
     */
    private function mapApiResponse(array $response, string $licenseKey, ?array $supplementary = null, ?array $existing = null, bool $preserveDomainRefusal = false): array
    {
        $license = $response['license'] ?? $response['license_details'] ?? $response;
        $features = $license['features'] ?? $response['features'] ?? [];

        if ($supplementary) {
            $suppLicense = $supplementary['license'] ?? $supplementary['license_details'] ?? [];
            $suppFeatures = $suppLicense['features'] ?? $supplementary['features'] ?? [];

            if (! empty($suppFeatures)) {
                $features = $suppFeatures;
            }
        }

        $featureSlugs = [];
        foreach ($features as $feature) {
            if (is_string($feature)) {
                $featureSlugs[] = $feature;
            } elseif (is_array($feature) && ! empty($feature['slug'])) {
                $featureSlugs[] = $feature['slug'];
            }
        }

        $licenseType = $license['license_type'] ?? $license['type'] ?? $response['type'] ?? '';
        $planName = $license['plan_name'] ?? ucfirst($licenseType);

        // Nexus sends the entitled tier under tier_slug (at the license object or
        // top level); fall back to the cached value so a refresh that omits it
        // doesn't wipe the known tier.
        $tierSlug = $license['tier_slug'] ?? $response['tier_slug'] ?? ($existing['tier_slug'] ?? '');

        // The renewal offer block (state, renew_url with coupon pre-applied,
        // discount offer). Rides the validate-success response; fall back to the
        // cached value so a refresh that omits it preserves a still-valid coupon —
        // but not one past its own `offer.expires_at`.
        $now = time();
        $renewal = self::withoutExpiredOffer($license['renewal'] ?? $response['renewal'] ?? ($existing['renewal'] ?? null), $now);

        // License-page details (Nexus 2026-10+). Older servers send none of these,
        // and Nexus sends `sites` and `buyer` as null unless the request's domain
        // holds an activation (so a domain-less refresh gets null). Absent or null,
        // each keeps the last known value, then falls back to empty.
        $buyer = $this->mapBuyer($license['buyer'] ?? $response['buyer'] ?? null) ?? ($existing['buyer'] ?? null);
        $sitesRaw = $license['sites'] ?? $response['sites'] ?? null;
        $siteRaw = $license['site'] ?? $response['site'] ?? null;

        return [
            'license_key' => $this->encryptor->encrypt($licenseKey),
            'status' => $license['status'] ?? 'active',
            // Raw machine-readable code from Nexus, stored verbatim so an
            // unrecognized value survives for classify()/display rather than
            // being collapsed. Empty for the common "active" path.
            // Empty when the server sent none: this is a fresh answer, so an old
            // code must not outlive the problem it described.
            'error_code' => $this->freshErrorCode($license, $response, $siteRaw, $existing, $preserveDomainRefusal),
            'license_type' => $licenseType,
            'plan_name' => $planName,
            'tier_slug' => $tierSlug,
            'expires_at' => $this->mapExpiresAt($response, $license),
            'max_activations' => (int) ($license['max_activations'] ?? 0),
            'activation_count' => (int) ($license['activation_count'] ?? 0),
            'customer_name' => $license['customer_name'] ?? ($buyer['name'] ?? ($existing['customer_name'] ?? '')),
            'customer_email' => $license['customer_email'] ?? ($buyer['email'] ?? ($existing['customer_email'] ?? '')),
            'features' => $featureSlugs,
            'renewal' => $renewal,
            'license_id' => $license['license_id'] ?? $response['license_id'] ?? ($existing['license_id'] ?? null),
            'manage_url' => (string) ($license['manage_url'] ?? $response['manage_url'] ?? ($existing['manage_url'] ?? '')),
            'upgrade_url' => (string) ($license['upgrade_url'] ?? $response['upgrade_url'] ?? ($existing['upgrade_url'] ?? '')),
            'support_url' => (string) ($license['support_url'] ?? $response['support_url'] ?? ($existing['support_url'] ?? '')),
            'buyer' => $buyer,
            'sites' => is_array($sitesRaw) ? $this->mapSites($sitesRaw) : ($existing['sites'] ?? null),
            'site' => is_array($siteRaw) ? $this->mapSiteState($siteRaw) : ($existing['site'] ?? null),
            'activated_at' => $existing['activated_at'] ?? $now,
            // Where the key came from and the domain it was activated on; set by
            // activate(), carried through every refresh.
            'source' => $existing['source'] ?? KeySource::MANUAL,
            'activated_domain' => $existing['activated_domain'] ?? '',
            // Last attempt to check with Nexus, answered or not.
            'last_validated_at' => $now,
            // Last time Nexus actually answered — what the stored details date from.
            'last_success_at' => $now,
        ];
    }

    /**
     * The expiry date to store. Nexus's top-level `expires_at` (on activate) follows
     * the subscription's paid period, while the one inside `license` is the stored
     * column and can trail it, so the top level wins whenever the reply has that
     * key. A top-level null is a lifetime license and stays "never expires" rather
     * than falling back to the nested date. A validate reply has no top-level key;
     * its nested date is already the effective one.
     *
     * Empty string means never expires, as everywhere the stored license is read.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $license
     */
    private function mapExpiresAt(array $response, array $license): string
    {
        if (array_key_exists('expires_at', $response)) {
            return (string) ($response['expires_at'] ?? '');
        }

        return (string) ($license['expires_at'] ?? '');
    }

    /**
     * Release the seat `$domain` holds on `$licenseKey`, reporting rather than
     * throwing. Leaves the stored license alone.
     *
     * @return array{removed_remotely: bool, error_code: string|null}
     */
    public function releaseSeat(string $licenseKey, string $domain, int $timeout = ApiClient::DEFAULT_TIMEOUT): array
    {
        try {
            $this->client->deactivate($licenseKey, $domain, $timeout);

            return ['removed_remotely' => true, 'error_code' => null];
        } catch (ApiException $e) {
            return ['removed_remotely' => false, 'error_code' => $e->getErrorCode()];
        } catch (Exception $e) {
            return ['removed_remotely' => false, 'error_code' => LicenseErrorCode::UNKNOWN];
        }
    }

    /**
     * The `error_code` to store from an answer: the one Nexus sent, or empty.
     *
     * One exception. A domain-less refresh says nothing about this site, so it keeps a
     * `domain_not_allowed` the last domain check stored (with `site.active` false).
     * Clearing it made the stored licence flip on every refreshStatus() +
     * refreshSites() pair, and each flip fired `wp_premium_sdk/license_changed` (#53).
     *
     * @param  array<string, mixed>  $license
     * @param  array<string, mixed>  $response
     * @param  mixed  $siteRaw
     * @param  array<string, mixed>|null  $existing
     */
    private function freshErrorCode(array $license, array $response, $siteRaw, ?array $existing, bool $preserveDomainRefusal): string
    {
        $code = (string) ($license['error_code'] ?? $response['error_code'] ?? '');

        if ($preserveDomainRefusal
            && $code === ''
            && ! is_array($siteRaw)
            && ($existing['error_code'] ?? '') === LicenseErrorCode::DOMAIN_NOT_ALLOWED
            && (($existing['site']['active'] ?? null) === false)) {
            return LicenseErrorCode::DOMAIN_NOT_ALLOWED;
        }

        return $code;
    }

    /**
     * Store what a failed check means.
     *
     * A transport failure (or an error with no code) says nothing about the
     * license, so the cached license stays and only the attempt time moves. Any
     * other code is Nexus refusing the key: that answer is stored, negative status
     * and all, so the site stops treating a refused license as active.
     *
     * A rate limit that says how long to wait (`Retry-After`) is remembered as
     * `retry_at`, at most MAX_RETRY_WAIT away, and refreshStatus() waits for it.
     *
     * `domain_not_allowed` is about this site's address, not the license: the
     * stored status stays, and `site.active` becomes false, which classify()
     * reports as `not_activated_here`.
     *
     * @return bool Whether Nexus answered (the refusal was stored).
     */
    private function recordFailedCheck(Exception $e, string $licenseKey): bool
    {
        $existing = $this->store->get('license');

        if (! $existing) {
            return false;
        }

        $now = time();

        if (! $e instanceof ApiException || $e->isTransient() || $e->getErrorCode() === LicenseErrorCode::UNKNOWN) {
            $existing['last_validated_at'] = $now;

            if ($e instanceof ApiException && $e->getErrorCode() === LicenseErrorCode::RATE_LIMITED && $e->getRetryAfter() !== null) {
                $existing['retry_at'] = $now + min(max($e->getRetryAfter(), 1), self::MAX_RETRY_WAIT);
            }

            $this->store->set('license', $existing);

            return false;
        }

        $code = $e->getErrorCode();

        if ($code === LicenseErrorCode::DOMAIN_NOT_ALLOWED) {
            $site = is_array($existing['site'] ?? null) ? $existing['site'] : ['is_counted' => null];
            $existing['site'] = ['active' => false] + $site;
            $existing['error_code'] = $code;
            $existing['last_validated_at'] = $now;
            $existing['last_success_at'] = $now;
            $this->store->set('license', $existing);

            return true;
        }
        $body = $e->getData();
        $refusedStatus = $this->statusForRefusal($code);

        if (is_array($body['license'] ?? null)) {
            // Nexus described the license alongside the refusal; store that.
            $refused = $this->mapApiResponse($body, $licenseKey, null, $existing);

            if (($refused['status'] ?? '') === LicenseErrorCode::ACTIVE || ($refused['status'] ?? '') === '') {
                $refused['status'] = $refusedStatus;
            }
        } else {
            $refused = $existing;
            $refused['status'] = $refusedStatus;
            $refused['last_validated_at'] = $now;
            $refused['last_success_at'] = $now;

            if (is_array($body['renewal'] ?? null)) {
                $refused['renewal'] = $body['renewal'];
            }
        }

        $refused['error_code'] = $code;
        $this->store->set('license', $refused);

        return true;
    }

    /**
     * The stored status a refusal code stands for. Anything that is not one of
     * the license states becomes "invalid", which classify() reports as such.
     */
    private function statusForRefusal(string $code): string
    {
        switch ($code) {
            case LicenseErrorCode::LICENSE_EXPIRED:
            case LicenseErrorCode::EXPIRED:
                return LicenseErrorCode::EXPIRED;
            case LicenseErrorCode::LICENSE_SUSPENDED:
            case LicenseErrorCode::SUSPENDED:
                return LicenseErrorCode::SUSPENDED;
            case 'license_revoked':
            case LicenseErrorCode::REVOKED:
                return LicenseErrorCode::REVOKED;
            case LicenseErrorCode::KEY_DISABLED:
            case LicenseErrorCode::DISABLED:
                return LicenseErrorCode::DISABLED;
            default:
                return LicenseErrorCode::INVALID;
        }
    }

    /**
     * @param  mixed  $buyer
     * @return array{name: string, email: string}|null
     */
    private function mapBuyer($buyer): ?array
    {
        if (! is_array($buyer)) {
            return null;
        }

        return [
            'name' => (string) ($buyer['name'] ?? ''),
            'email' => (string) ($buyer['email'] ?? ''),
        ];
    }

    /**
     * Keep the known fields of each site on the license, nothing else.
     *
     * @param  array<int, mixed>  $sites
     * @return array<int, array{id: int|string|null, domain: string, site_url: string, is_counted: bool, activated_at: string|null, last_check_at: string|null}>
     */
    private function mapSites(array $sites): array
    {
        $mapped = [];

        foreach ($sites as $site) {
            if (! is_array($site) || empty($site['domain'])) {
                continue;
            }

            $mapped[] = [
                'id' => $site['id'] ?? null,
                'domain' => (string) $site['domain'],
                'site_url' => (string) ($site['site_url'] ?? ''),
                'is_counted' => (bool) ($site['is_counted'] ?? true),
                'activated_at' => isset($site['activated_at']) ? (string) $site['activated_at'] : null,
                'last_check_at' => isset($site['last_check_at']) ? (string) $site['last_check_at'] : null,
            ];
        }

        return $mapped;
    }

    /**
     * This site's own seat as Nexus sees it. A missing flag stays null ("not said").
     *
     * @param  array<string, mixed>  $site
     * @return array{active: bool|null, is_counted: bool|null}
     */
    private function mapSiteState(array $site): array
    {
        return [
            'active' => array_key_exists('active', $site) ? (bool) $site['active'] : null,
            'is_counted' => array_key_exists('is_counted', $site) ? (bool) $site['is_counted'] : null,
        ];
    }

    /**
     * Nexus just answered a check made with this site's domain, so the domain holds
     * an activation: a license stored before `activated_domain` existed learns it
     * here. A known domain is never overwritten — that is how a change is noticed.
     *
     * @param  array<string, mixed>  $licenseData
     * @return array<string, mixed>
     */
    private function withActivatedDomain(array $licenseData): array
    {
        if (($licenseData['activated_domain'] ?? '') === '' && ($licenseData['status'] ?? '') === LicenseErrorCode::ACTIVE) {
            $licenseData['activated_domain'] = Request::normaliseDomain(Request::currentDomain());
        }

        return $licenseData;
    }

    /**
     * @throws LicenseActionException When a wp-config constant or the network admin
     *                                manages the key.
     */
    private function refuseWhenManaged(): void
    {
        $code = $this->keySource !== null ? $this->keySource->refusalCode() : null;

        if ($code === LicenseErrorCode::KEY_FROM_CONSTANT) {
            throw new LicenseActionException($code, 'The license key is set in wp-config.php. Change it there.');
        }

        if ($code === LicenseErrorCode::NETWORK_MANAGED) {
            throw new LicenseActionException($code, 'The license is managed by your network admin.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function publicData(array $data): array
    {
        if (! empty($data['license_key'])) {
            try {
                $key = $this->encryptor->decrypt($data['license_key']);

                // Unreadable key (salts rotated, cipher key lost) — omit the masked
                // value rather than fail; classify() reports `key_unreadable`.
                if ($key !== null) {
                    $data['license_key_masked'] = $this->maskKey($key);
                }
            } catch (Exception $e) {
                // Corrupt/unreadable key — omit the masked value rather than fail.
            }
        }

        unset($data['license_key']);

        if (array_key_exists('renewal', $data)) {
            $data['renewal'] = self::withoutExpiredOffer($data['renewal'], time());
        }

        return $data;
    }

    /**
     * Mask a license key for display, revealing only the last four characters.
     */
    private function maskKey(string $key): string
    {
        $length = strlen($key);

        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        return str_repeat('•', $length - 4).substr($key, -4);
    }
}
