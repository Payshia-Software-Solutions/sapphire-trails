<?php

class Referral
{
    private $pdo;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Global default referral program configuration
     */
    public function getDefaultSettings(): array
    {
        return [
            'program_enabled' => true,
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'commission_basis' => 'gross',
            'guest_discount_type' => 'percentage',
            'guest_discount_value' => 5.0,
            'discount_bear_mode' => 'split',
            'agent_discount_share_percent' => 50.0,
            'min_booking_amount' => 0.0,
            'attribution_days' => 30,
            'require_admin_approval' => true,
            'auto_approve_on_booking_confirm' => true,
            // Variant codes: agents can share BASECODE + number (e.g. THILI5, THILI10)
            // where the number is the guest discount %. Capped at this value.
            'variant_codes_enabled' => true,
            'max_variant_discount_percent' => 10.0,
        ];
    }

    /**
     * Load global referral settings from site_content
     */
    public function getSettings(): array
    {
        $defaults = $this->getDefaultSettings();
        $stmt = $this->pdo->prepare("SELECT content FROM site_content WHERE section_key = 'referral_settings'");
        $stmt->execute();
        $raw = $stmt->fetchColumn();
        if ($raw) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)) {
                return array_merge($defaults, $parsed);
            }
        }
        return $defaults;
    }

    /**
     * Save global referral settings to site_content
     */
    public function saveSettings(array $data): array
    {
        $current = $this->getSettings();
        $merged = array_merge($current, [
            'program_enabled' => isset($data['program_enabled']) ? (bool)$data['program_enabled'] : $current['program_enabled'],
            'commission_type' => in_array($data['commission_type'] ?? '', ['percentage', 'fixed'], true) ? $data['commission_type'] : $current['commission_type'],
            'commission_value' => max(0.0, floatval($data['commission_value'] ?? $current['commission_value'])),
            'commission_basis' => in_array($data['commission_basis'] ?? '', ['gross', 'net'], true) ? $data['commission_basis'] : $current['commission_basis'],
            'guest_discount_type' => in_array($data['guest_discount_type'] ?? '', ['none', 'percentage', 'fixed'], true) ? $data['guest_discount_type'] : $current['guest_discount_type'],
            'guest_discount_value' => max(0.0, floatval($data['guest_discount_value'] ?? $current['guest_discount_value'])),
            'discount_bear_mode' => in_array($data['discount_bear_mode'] ?? '', ['company', 'split', 'agent'], true) ? $data['discount_bear_mode'] : $current['discount_bear_mode'],
            'agent_discount_share_percent' => min(100.0, max(0.0, floatval($data['agent_discount_share_percent'] ?? $current['agent_discount_share_percent']))),
            'min_booking_amount' => max(0.0, floatval($data['min_booking_amount'] ?? $current['min_booking_amount'])),
            'attribution_days' => max(1, intval($data['attribution_days'] ?? $current['attribution_days'])),
            'require_admin_approval' => true,
            'auto_approve_on_booking_confirm' => isset($data['auto_approve_on_booking_confirm']) ? (bool)$data['auto_approve_on_booking_confirm'] : $current['auto_approve_on_booking_confirm'],
            'variant_codes_enabled' => isset($data['variant_codes_enabled']) ? (bool)$data['variant_codes_enabled'] : (bool)$current['variant_codes_enabled'],
            'max_variant_discount_percent' => min(100.0, max(0.0, floatval($data['max_variant_discount_percent'] ?? $current['max_variant_discount_percent']))),
        ]);

        if ($merged['commission_type'] === 'percentage') {
            $merged['commission_value'] = min(100.0, $merged['commission_value']);
        }
        if ($merged['guest_discount_type'] === 'percentage') {
            $merged['guest_discount_value'] = min(100.0, $merged['guest_discount_value']);
        }
        if ($merged['discount_bear_mode'] === 'company') {
            $merged['agent_discount_share_percent'] = 0.0;
        } elseif ($merged['discount_bear_mode'] === 'agent') {
            $merged['agent_discount_share_percent'] = 100.0;
        }

        $stmtCheck = $this->pdo->prepare("SELECT COUNT(*) FROM site_content WHERE section_key = 'referral_settings'");
        $stmtCheck->execute();
        $exists = $stmtCheck->fetchColumn() > 0;
        $json = json_encode($merged);

        if ($exists) {
            $stmt = $this->pdo->prepare("UPDATE site_content SET content = ? WHERE section_key = 'referral_settings'");
            $stmt->execute([$json]);
        } else {
            $stmt = $this->pdo->prepare("INSERT INTO site_content (section_key, content) VALUES ('referral_settings', ?)");
            $stmt->execute([$json]);
        }

        return $merged;
    }

    /**
     * Resolve effective rules for an agent (per-agent override -> global settings fallback)
     */
    public function resolveEffectiveRules(?array $agent = null): array
    {
        $global = $this->getSettings();
        if (!$agent) {
            return $global;
        }

        $bearMode = $agent['discount_bear_mode'] ?? $global['discount_bear_mode'];
        $agentSharePercent = $agent['agent_discount_share_percent'] !== null
            ? floatval($agent['agent_discount_share_percent'])
            : floatval($global['agent_discount_share_percent']);

        if ($bearMode === 'company') {
            $agentSharePercent = 0.0;
        } elseif ($bearMode === 'agent') {
            $agentSharePercent = 100.0;
        }

        return [
            'program_enabled' => (bool)$global['program_enabled'],
            'commission_type' => $agent['commission_type'] ?: $global['commission_type'],
            'commission_value' => $agent['commission_value'] !== null ? floatval($agent['commission_value']) : floatval($global['commission_value']),
            'commission_basis' => $global['commission_basis'] ?? 'gross',
            'guest_discount_type' => $agent['guest_discount_type'] ?: $global['guest_discount_type'],
            'guest_discount_value' => $agent['guest_discount_value'] !== null ? floatval($agent['guest_discount_value']) : floatval($global['guest_discount_value']),
            'discount_bear_mode' => $bearMode,
            'agent_discount_share_percent' => min(100.0, max(0.0, $agentSharePercent)),
            'min_booking_amount' => floatval($global['min_booking_amount'] ?? 0),
            'attribution_days' => intval($global['attribution_days'] ?? 30),
            'auto_approve_on_booking_confirm' => (bool)($global['auto_approve_on_booking_confirm'] ?? true),
            'variant_codes_enabled' => !$this->isFixedAgent($agent) && (bool)($global['variant_codes_enabled'] ?? true),
            'max_variant_discount_percent' => $this->resolveVariantMax($agent, $global),
            'fixed_code_only' => $this->isFixedAgent($agent),
        ];
    }

    /**
     * Per-agent variant cap (NULL = use global setting)
     */
    private function resolveVariantMax(?array $agent, array $global): float
    {
        if ($agent && isset($agent['max_variant_discount_percent']) && $agent['max_variant_discount_percent'] !== null && $agent['max_variant_discount_percent'] !== '') {
            return min(100.0, max(0.0, floatval($agent['max_variant_discount_percent'])));
        }
        return floatval($global['max_variant_discount_percent'] ?? 10);
    }

    /**
     * Normalize an admin-supplied variant cap: '' / null => NULL (use global)
     */
    private function normalizeVariantMax($value): ?float
    {
        if ($value === '' || $value === null) {
            return null;
        }
        return min(100.0, max(0.0, floatval($value)));
    }

    /**
     * Add the max_variant_discount_percent column on databases that haven't run the migration yet
     */
    private function ensureVariantMaxColumn(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'referral_agents' AND COLUMN_NAME = 'max_variant_discount_percent'
        ");
        $stmt->execute();
        if ((int)$stmt->fetchColumn() === 0) {
            $this->pdo->exec("ALTER TABLE `referral_agents` ADD COLUMN `max_variant_discount_percent` DECIMAL(5,2) NULL AFTER `agent_discount_share_percent`");
        }
    }

    private function saveVariantMax(int $agentId, array $data): void
    {
        if (array_key_exists('fixed_code_only', $data)) {
            $this->ensureFixedCodeColumn();
            $stmt = $this->pdo->prepare("UPDATE referral_agents SET fixed_code_only = ? WHERE id = ?");
            $stmt->execute([!empty($data['fixed_code_only']) ? 1 : 0, $agentId]);
        }
        if (!array_key_exists('max_variant_discount_percent', $data)) {
            return;
        }
        $this->ensureVariantMaxColumn();
        $stmt = $this->pdo->prepare("UPDATE referral_agents SET max_variant_discount_percent = ? WHERE id = ?");
        $stmt->execute([$this->normalizeVariantMax($data['max_variant_discount_percent']), $agentId]);
    }

    /**
     * Add the fixed_code_only column on databases that haven't run the migration yet.
     * fixed_code_only = 1: the agent has exactly one code (digits allowed, e.g. STEPHANIE5)
     * with their fixed rates; variant codes (CODE + number) are disabled for them.
     */
    public function ensureFixedCodeColumn(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        $this->ensureVariantMaxColumn();
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'referral_agents' AND COLUMN_NAME = 'fixed_code_only'
        ");
        $stmt->execute();
        if ((int)$stmt->fetchColumn() === 0) {
            $this->pdo->exec("ALTER TABLE `referral_agents` ADD COLUMN `fixed_code_only` TINYINT(1) NOT NULL DEFAULT 0 AFTER `max_variant_discount_percent`");
        }
    }

    private function isFixedAgent(?array $agent): bool
    {
        return $agent && !empty($agent['fixed_code_only']);
    }

    /**
     * Calculate exact guest discount, company/agent discount split, and net agent commission
     * Example: gross=10000, commission=10% (1000), guest_discount=5% (500), split=50%:
     *   guest_discount=500, net_booking=9500, company_share=250, agent_share=250, net_commission=750
     */
    public function calculateBreakdown(float $grossAmount, ?array $agent = null): array
    {
        $rules = $this->resolveEffectiveRules($agent);
        $gross = max(0.0, round($grossAmount, 2));
        $minAmount = floatval($rules['min_booking_amount'] ?? 0);

        if ($gross <= 0 || ($minAmount > 0 && $gross < $minAmount)) {
            return [
                'eligible' => $gross > 0 && $gross >= $minAmount,
                'gross_amount' => $gross,
                'guest_discount_amount' => 0.00,
                'net_booking_amount' => $gross,
                'company_discount_share' => 0.00,
                'agent_discount_share' => 0.00,
                'gross_commission_amount' => 0.00,
                'net_commission_amount' => 0.00,
                'rules' => $rules,
            ];
        }

        // 1. Guest Discount
        $guestDiscount = 0.0;
        if ($rules['guest_discount_type'] === 'percentage') {
            $guestDiscount = round($gross * (floatval($rules['guest_discount_value']) / 100.0), 2);
        } elseif ($rules['guest_discount_type'] === 'fixed') {
            $guestDiscount = round(floatval($rules['guest_discount_value']), 2);
        }
        $guestDiscount = min($gross, max(0.0, $guestDiscount));
        $netBooking = max(0.0, round($gross - $guestDiscount, 2));

        // 2. Gross Agent Commission (on gross or net depending on setting; default gross)
        $commissionBase = ($rules['commission_basis'] === 'net') ? $netBooking : $gross;
        $grossCommission = 0.0;
        if ($rules['commission_type'] === 'percentage') {
            $grossCommission = round($commissionBase * (floatval($rules['commission_value']) / 100.0), 2);
        } elseif ($rules['commission_type'] === 'fixed') {
            $grossCommission = round(floatval($rules['commission_value']), 2);
        }
        $grossCommission = max(0.0, $grossCommission);

        // 3. Discount Cost Sharing (Company vs Agent)
        $agentSharePct = floatval($rules['agent_discount_share_percent']);
        $agentDiscountShare = round($guestDiscount * ($agentSharePct / 100.0), 2);
        $companyDiscountShare = round($guestDiscount - $agentDiscountShare, 2);

        // 4. Net Agent Commission after deducting agent's share of guest discount
        $netCommission = max(0.0, round($grossCommission - $agentDiscountShare, 2));

        return [
            'eligible' => true,
            'gross_amount' => $gross,
            'guest_discount_amount' => $guestDiscount,
            'net_booking_amount' => $netBooking,
            'company_discount_share' => $companyDiscountShare,
            'agent_discount_share' => $agentDiscountShare,
            'gross_commission_amount' => $grossCommission,
            'net_commission_amount' => $netCommission,
            'rules' => $rules,
        ];
    }

    /**
     * Clean a code to the allowed format: uppercase letters only.
     * Codes must never contain digits, because a trailing number means a discount (THILI10 = 10%).
     */
    public function sanitizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^a-zA-Z]/', '', trim($code)));
    }

    /**
     * Fixed-code agents may use digits (STEPHANIE5): uppercase letters and digits only.
     */
    public function sanitizeFixedCode(string $code): string
    {
        return strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', trim($code)));
    }

    /**
     * Reserved / offensive words. Keep in sync with client/src/lib/referrals-data.ts
     * BLOCKED_CONTAINS: rejected anywhere inside a code. BLOCKED_EXACT: rejected only as the whole code
     * (short words like ASS would otherwise block real names such as HASSAN).
     */
    private const BLOCKED_CONTAINS = ['ADMIN', 'SAPPHIRE', 'STAFF', 'OFFICIAL', 'SUPPORT', 'DISCOUNT', 'PROMO', 'COUPON', 'VOUCHER', 'FREE', 'REFUND', 'TEST', 'DEMO', 'NULL', 'FUCK', 'SHIT', 'BITCH', 'CUNT', 'DICK', 'PUSSY', 'PORN', 'NIGGER', 'NIGGA', 'WHORE', 'SLUT', 'BASTARD', 'RAPE', 'NAZI', 'HITLER', 'PAKAYA', 'HUTHTHA', 'HUTTA', 'PUKA', 'KARIYA', 'BALLA', 'WESI', 'HUKA', 'KIMBA'];
    private const BLOCKED_EXACT = ['ASS', 'SEX', 'FAG', 'GOD', 'OWNER', 'ROOT', 'SYSTEM', 'GUEST', 'USER', 'ST', 'STL', 'BOOK', 'BOOKING', 'TOUR', 'TOURS', 'GEM', 'GEMS', 'OFFER', 'SALE', 'DEAL'];

    /**
     * Returns the blocked word found in a code, or null if the code is allowed.
     */
    public function findBlockedWord(string $code): ?string
    {
        $code = strtoupper($code);
        if (in_array($code, self::BLOCKED_EXACT, true)) {
            return $code;
        }
        foreach (self::BLOCKED_CONTAINS as $word) {
            if (strpos($code, $word) !== false) {
                return $word;
            }
        }
        return null;
    }

    /**
     * Validate an admin/user-chosen code. Throws on invalid format or blocked words.
     */
    private function assertValidCode(string $code, bool $fixed = false, ?int $agentId = null): void
    {
        if ($fixed) {
            if (!preg_match('/^[A-Z][A-Z0-9]{2,19}$/', $code)) {
                throw new Exception('Fixed referral code must be 3-20 letters/numbers and start with a letter (e.g. STEPHANIE5).');
            }
        } elseif (!preg_match('/^[A-Z]{3,20}$/', $code)) {
            throw new Exception('Referral code must be 3-20 letters only (no numbers or symbols). Numbers are added by agents for discounts, e.g. THILI10. Enable "Fixed code only" to use numbers.');
        }
        if ($this->findBlockedWord($code) !== null) {
            throw new Exception('This referral code contains a reserved or inappropriate word. Please choose a different code.');
        }
        $this->assertNoVariantClash($code, $fixed, $agentId);
    }

    /**
     * A fixed code like STEPHANIE5 must not look like a variant of another agent's code (STEPHANIE),
     * and a variant-enabled code must not be the prefix of an existing fixed code.
     */
    private function assertNoVariantClash(string $code, bool $fixed, ?int $agentId): void
    {
        $this->ensureFixedCodeColumn();
        if ($fixed && preg_match('/^(.+?)(\d+)$/', $code, $m)) {
            $owner = $this->getAgentByCode($m[1]);
            if ($owner && (int)$owner['id'] !== (int)$agentId && !$this->isFixedAgent($owner)) {
                throw new Exception("This code clashes with agent code {$m[1]} (it would read as their {$m[2]}% variant). Choose a different code.");
            }
        }
        if (!$fixed) {
            $stmt = $this->pdo->prepare("
                SELECT referral_code FROM referral_agents
                WHERE fixed_code_only = 1 AND id <> ? AND UPPER(referral_code) REGEXP ?
                LIMIT 1
            ");
            $stmt->execute([(int)$agentId, '^' . preg_quote($code) . '[0-9]+$']);
            $clash = $stmt->fetchColumn();
            if ($clash) {
                throw new Exception("This code clashes with fixed code {$clash}. Choose a different code.");
            }
        }
    }

    private function isUsableCode(string $code): bool
    {
        return strlen($code) >= 3 && $this->findBlockedWord($code) === null && !$this->getAgentByCode($code);
    }

    /**
     * Generate a short, memorable unique referral code from letters only (e.g. THILINA, THILIR, THILIA)
     */
    public function generateUniqueCode(string $name, ?string $preferred = null): string
    {
        if ($preferred) {
            $candidate = substr($this->sanitizeCode($preferred), 0, 20);
            if ($this->isUsableCode($candidate)) {
                return $candidate;
            }
        }

        $words = array_values(array_filter(array_map(
            fn($w) => $this->sanitizeCode($w),
            preg_split('/\s+/', trim($name)) ?: []
        )));
        $first = substr($words[0] ?? '', 0, 8);
        if (strlen($first) < 3 || $this->findBlockedWord($first) !== null) {
            $first = 'TRAIL';
        }

        $candidates = [];
        if (strlen($first) >= 4) {
            $candidates[] = $first; // THILINA
        }
        $prefix = substr($first, 0, 5);
        // Add initials of the other name words: THILI + R (Ruwan) => THILIR
        for ($k = 1; $k < count($words); $k++) {
            $candidates[] = $prefix . substr($words[$k], 0, 1);
            $candidates[] = $prefix . substr($words[$k], 0, 2);
        }
        foreach ($candidates as $candidate) {
            if ($this->isUsableCode($candidate)) {
                return $candidate;
            }
        }

        // Fallback: prefix + letter suffix (THILIA, THILIB ... THILIAA ...)
        foreach (['', 'A'] as $lead) {
            foreach (range('A', 'Z') as $letter) {
                $code = $prefix . $lead . $letter;
                if ($this->isUsableCode($code)) {
                    return $code;
                }
            }
        }
        for ($i = 0; $i < 50; $i++) {
            $code = $prefix . chr(random_int(65, 90)) . chr(random_int(65, 90)) . chr(random_int(65, 90));
            if ($this->isUsableCode($code)) {
                return $code;
            }
        }
        throw new Exception('Could not generate a unique referral code');
    }

    /**
     * Rename existing codes that contain digits or symbols (e.g. THILI27, ST-THILINAP-5589)
     * to letter-only codes. The old code is kept in legacy_referral_code so shared links keep working.
     * Safe to call repeatedly; does nothing once all codes are clean.
     */
    public function normalizeLegacyCodes(): int
    {
        $this->ensureLegacyCodeColumn();
        $this->ensureFixedCodeColumn();
        $rows = $this->pdo->query("
            SELECT ra.id, ra.referral_code, ra.legacy_referral_code, u.name AS user_name
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            WHERE ra.referral_code IS NOT NULL AND ra.referral_code NOT REGEXP '^[A-Za-z]{3,20}$'
              AND ra.fixed_code_only = 0
        ")->fetchAll(PDO::FETCH_ASSOC);

        $count = 0;
        foreach ($rows as $row) {
            $newCode = $this->generateUniqueCode((string)$row['user_name']);
            $legacy = $row['legacy_referral_code'] ?: $row['referral_code'];
            $stmt = $this->pdo->prepare("UPDATE referral_agents SET referral_code = ?, legacy_referral_code = ? WHERE id = ?");
            $stmt->execute([$newCode, $legacy, $row['id']]);
            $count++;
        }
        return $count;
    }

    private function ensureLegacyCodeColumn(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'referral_agents' AND COLUMN_NAME = 'legacy_referral_code'
        ");
        $stmt->execute();
        if ((int)$stmt->fetchColumn() === 0) {
            $this->pdo->exec("ALTER TABLE `referral_agents` ADD COLUMN `legacy_referral_code` VARCHAR(50) NULL AFTER `referral_code`");
        }
    }

    public function getAgentById($id)
    {
        $stmt = $this->pdo->prepare("
            SELECT ra.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone, u.type AS user_type
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            WHERE ra.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getAgentByUserId($userId)
    {
        $stmt = $this->pdo->prepare("
            SELECT ra.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone, u.type AS user_type
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            WHERE ra.user_id = ?
        ");
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getAgentByCode(string $code)
    {
        $stmt = $this->pdo->prepare("
            SELECT ra.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            WHERE UPPER(ra.referral_code) = UPPER(?)
        ");
        $stmt->execute([trim($code)]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function findApprovedAgentByExactCode(string $code)
    {
        $stmt = $this->pdo->prepare("
            SELECT ra.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            WHERE UPPER(ra.referral_code) = UPPER(?) AND ra.status = 'approved'
        ");
        $stmt->execute([trim($code)]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($agent) {
            return $agent;
        }

        // Old codes renamed by normalizeLegacyCodes() keep working (shared links, printed cards)
        try {
            $stmt = $this->pdo->prepare("
                SELECT ra.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone
                FROM referral_agents ra
                INNER JOIN users u ON ra.user_id = u.id
                WHERE UPPER(ra.legacy_referral_code) = UPPER(?) AND ra.status = 'approved'
            ");
            $stmt->execute([trim($code)]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return false; // legacy column not created yet
        }
    }

    /**
     * Resolve an approved agent by code. Supports discount variant codes:
     * "THILI10" -> agent "THILI" with a 10% guest discount (exact matches always win).
     * For variants, 'referral_code' is the full code used, 'base_referral_code' the agent's code.
     */
    public function getApprovedAgentByCode(string $code)
    {
        $code = strtoupper(trim($code));
        $agent = $this->findApprovedAgentByExactCode($code);
        if ($agent) {
            $agent['base_referral_code'] = $agent['referral_code'];
            $agent['variant_discount_percent'] = null;
            return $agent;
        }

        $settings = $this->getSettings();
        if (empty($settings['variant_codes_enabled'])) {
            return false;
        }
        if (!preg_match('/^(.+?)(\d{1,3})$/', $code, $m)) {
            return false;
        }
        $percent = intval($m[2]);
        // Reject leading zeros ("THILI05") so each discount has a single canonical code
        if ($percent < 1 || $m[2] !== (string)$percent) {
            return false;
        }

        $agent = $this->findApprovedAgentByExactCode($m[1]);
        if (!$agent || $this->isFixedAgent($agent)) {
            return false; // fixed-code agents have exactly one code, no variants
        }
        if ($percent > $this->resolveVariantMax($agent, $settings)) {
            return false;
        }

        $agent['base_referral_code'] = $agent['referral_code'];
        $agent['referral_code'] = $agent['referral_code'] . $percent;
        $agent['variant_discount_percent'] = $percent;
        $agent['guest_discount_type'] = 'percentage';
        $agent['guest_discount_value'] = (float)$percent;
        return $agent;
    }

    public function applyForAgent(int $userId, array $data)
    {
        $existing = $this->getAgentByUserId($userId);
        $agentType = trim((string)($data['agent_type'] ?? 'customer_agent'));
        $note = trim((string)($data['application_note'] ?? ''));

        if ($existing) {
            if ($existing['status'] === 'rejected') {
                $stmt = $this->pdo->prepare("
                    UPDATE referral_agents
                    SET status = 'pending', agent_type = ?, application_note = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$agentType, $note, $existing['id']]);
                return $this->getAgentById($existing['id']);
            }
            return $existing;
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO referral_agents (user_id, status, agent_type, application_note)
            VALUES (?, 'pending', ?, ?)
        ");
        $stmt->execute([$userId, $agentType, $note]);
        return $this->getAgentById($this->pdo->lastInsertId());
    }

    public function createOrApproveAgentForUser(int $userId, array $data, ?int $adminId = null)
    {
        $userStmt = $this->pdo->prepare("SELECT id, name, email FROM users WHERE id = ?");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new Exception('Registered user not found');
        }

        $existing = $this->getAgentByUserId($userId);
        $preferredCode = !empty($data['referral_code']) ? trim((string)$data['referral_code']) : null;

        $this->ensureFixedCodeColumn();
        $fixed = array_key_exists('fixed_code_only', $data)
            ? !empty($data['fixed_code_only'])
            : $this->isFixedAgent($existing ?: null);

        if ($existing) {
            $code = $existing['referral_code'];
            if ($preferredCode && strcasecmp($preferredCode, (string)$code) !== 0) {
                $codeOwner = $this->getAgentByCode($preferredCode);
                if ($codeOwner && (int)$codeOwner['id'] !== (int)$existing['id']) {
                    throw new Exception('This referral code is already assigned to another agent');
                }
                $code = $fixed ? $this->sanitizeFixedCode($preferredCode) : $this->sanitizeCode($preferredCode);
            }
            if (empty($code)) {
                $code = $this->generateUniqueCode($user['name'], $preferredCode);
            }

            // updateAgent validates the code against the (possibly new) fixed flag
            return $this->updateAgent($existing['id'], array_merge($data, [
                'referral_code' => $code,
                'status' => $data['status'] ?? 'approved',
                'approved_by' => $adminId,
            ]));
        }

        if ($fixed && $preferredCode) {
            $code = $this->sanitizeFixedCode($preferredCode);
            $this->assertValidCode($code, true);
            if ($this->getAgentByCode($code)) {
                throw new Exception('This referral code is already assigned to another agent');
            }
        } else {
            $code = $this->generateUniqueCode($user['name'], $preferredCode);
        }
        $overrides = $this->extractOverrides($data);

        $stmt = $this->pdo->prepare("
            INSERT INTO referral_agents (
                user_id, referral_code, status, agent_type, admin_note,
                commission_type, commission_value, guest_discount_type, guest_discount_value,
                discount_bear_mode, agent_discount_share_percent, approved_by, approved_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $userId,
            $code,
            $data['status'] ?? 'approved',
            $data['agent_type'] ?? 'customer_agent',
            $data['admin_note'] ?? null,
            $overrides['commission_type'],
            $overrides['commission_value'],
            $overrides['guest_discount_type'],
            $overrides['guest_discount_value'],
            $overrides['discount_bear_mode'],
            $overrides['agent_discount_share_percent'],
            $adminId,
        ]);

        $newId = (int)$this->pdo->lastInsertId();
        $this->saveVariantMax($newId, $data);
        return $this->getAgentById($newId);
    }

    public function updateAgent(int $agentId, array $data)
    {
        $existing = $this->getAgentById($agentId);
        if (!$existing) {
            return null;
        }

        $status = $data['status'] ?? $existing['status'];
        if (!in_array($status, ['pending', 'approved', 'rejected', 'suspended'], true)) {
            throw new Exception('Invalid agent status');
        }

        $this->ensureFixedCodeColumn();
        $wasFixed = $this->isFixedAgent($existing);
        $fixed = array_key_exists('fixed_code_only', $data) ? !empty($data['fixed_code_only']) : $wasFixed;

        $code = $existing['referral_code'];
        if (!empty($data['referral_code']) && strcasecmp(trim((string)$data['referral_code']), (string)$code) !== 0) {
            $cleanCode = strtoupper(trim((string)$data['referral_code']));
            $this->assertValidCode($cleanCode, $fixed, $agentId);
            $owner = $this->getAgentByCode($cleanCode);
            if ($owner && (int)$owner['id'] !== $agentId) {
                throw new Exception('Referral code is already in use');
            }
            $code = $cleanCode;
        } elseif ($status === 'approved' && empty($code)) {
            $code = $this->generateUniqueCode($existing['user_name'] ?? 'AGENT');
        } elseif (!empty($code) && $fixed !== $wasFixed) {
            // Toggling fixed mode on an unchanged code: re-check format and clashes
            $this->assertValidCode(strtoupper((string)$code), $fixed, $agentId);
        }

        $overrides = $this->extractOverrides($data, $existing);

        $approvedAt = $existing['approved_at'];
        $approvedBy = $existing['approved_by'];
        if ($status === 'approved' && empty($approvedAt)) {
            $approvedAt = date('Y-m-d H:i:s');
            $approvedBy = $data['approved_by'] ?? $approvedBy;
        }

        $stmt = $this->pdo->prepare("
            UPDATE referral_agents
            SET referral_code = ?,
                status = ?,
                agent_type = ?,
                admin_note = ?,
                commission_type = ?,
                commission_value = ?,
                guest_discount_type = ?,
                guest_discount_value = ?,
                discount_bear_mode = ?,
                agent_discount_share_percent = ?,
                approved_by = ?,
                approved_at = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([
            $code,
            $status,
            $data['agent_type'] ?? $existing['agent_type'],
            array_key_exists('admin_note', $data) ? $data['admin_note'] : $existing['admin_note'],
            $overrides['commission_type'],
            $overrides['commission_value'],
            $overrides['guest_discount_type'],
            $overrides['guest_discount_value'],
            $overrides['discount_bear_mode'],
            $overrides['agent_discount_share_percent'],
            $approvedBy,
            $approvedAt,
            $agentId,
        ]);

        $this->saveVariantMax($agentId, $data);
        return $this->getAgentById($agentId);
    }

    private function extractOverrides(array $data, ?array $existing = null): array
    {
        $useCustom = !empty($data['use_custom_rates']);
        if (array_key_exists('use_custom_rates', $data) && !$useCustom) {
            return [
                'commission_type' => null,
                'commission_value' => null,
                'guest_discount_type' => null,
                'guest_discount_value' => null,
                'discount_bear_mode' => null,
                'agent_discount_share_percent' => null,
            ];
        }

        $commType = array_key_exists('commission_type', $data) ? ($data['commission_type'] ?: null) : ($existing['commission_type'] ?? null);
        $commVal = array_key_exists('commission_value', $data)
            ? ($data['commission_value'] === '' || $data['commission_value'] === null ? null : max(0.0, floatval($data['commission_value'])))
            : ($existing['commission_value'] ?? null);

        $discType = array_key_exists('guest_discount_type', $data) ? ($data['guest_discount_type'] ?: null) : ($existing['guest_discount_type'] ?? null);
        $discVal = array_key_exists('guest_discount_value', $data)
            ? ($data['guest_discount_value'] === '' || $data['guest_discount_value'] === null ? null : max(0.0, floatval($data['guest_discount_value'])))
            : ($existing['guest_discount_value'] ?? null);

        $bearMode = array_key_exists('discount_bear_mode', $data) ? ($data['discount_bear_mode'] ?: null) : ($existing['discount_bear_mode'] ?? null);
        $sharePct = array_key_exists('agent_discount_share_percent', $data)
            ? ($data['agent_discount_share_percent'] === '' || $data['agent_discount_share_percent'] === null ? null : min(100.0, max(0.0, floatval($data['agent_discount_share_percent']))))
            : ($existing['agent_discount_share_percent'] ?? null);

        if ($bearMode === 'company') {
            $sharePct = 0.0;
        } elseif ($bearMode === 'agent') {
            $sharePct = 100.0;
        }

        return [
            'commission_type' => $commType,
            'commission_value' => $commVal,
            'guest_discount_type' => $discType,
            'guest_discount_value' => $discVal,
            'discount_bear_mode' => $bearMode,
            'agent_discount_share_percent' => $sharePct,
        ];
    }

    public function getAllAgents(): array
    {
        try {
            $this->normalizeLegacyCodes();
        } catch (Exception $e) {
            error_log('Referral code normalization failed: ' . $e->getMessage());
        }
        $stmt = $this->pdo->query("
            SELECT ra.*,
                   u.name AS user_name,
                   u.email AS user_email,
                   u.phone AS user_phone,
                   u.type AS user_type,
                   COALESCE(COUNT(rc.id), 0) AS total_referrals,
                   COALESCE(SUM(CASE WHEN rc.status IN ('pending','approved','paid') THEN rc.net_booking_amount ELSE 0 END), 0) AS total_sales_generated,
                   COALESCE(SUM(CASE WHEN rc.status = 'pending' THEN rc.net_commission_amount ELSE 0 END), 0) AS pending_commission,
                   COALESCE(SUM(CASE WHEN rc.status = 'approved' THEN rc.net_commission_amount ELSE 0 END), 0) AS approved_commission,
                   COALESCE(SUM(CASE WHEN rc.status = 'paid' THEN rc.net_commission_amount ELSE 0 END), 0) AS paid_commission
            FROM referral_agents ra
            INNER JOIN users u ON ra.user_id = u.id
            LEFT JOIN referral_commissions rc ON rc.agent_id = ra.id
            GROUP BY ra.id
            ORDER BY FIELD(ra.status, 'pending', 'approved', 'suspended', 'rejected'), ra.created_at DESC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function incrementClicks(string $code): bool
    {
        $agent = $this->getApprovedAgentByCode($code);
        if (!$agent) {
            return false;
        }
        $code = $agent['base_referral_code'];
        $stmt = $this->pdo->prepare("
            UPDATE referral_agents
            SET total_clicks = total_clicks + 1
            WHERE UPPER(referral_code) = UPPER(?) AND status = 'approved'
        ");
        $stmt->execute([trim($code)]);
        return $stmt->rowCount() > 0;
    }

    public function recordCommission(array $agent, int $bookingId, array $breakdown)
    {
        $rules = $breakdown['rules'];
        $stmt = $this->pdo->prepare("
            INSERT INTO referral_commissions (
                agent_id, user_id, booking_id, referral_code,
                gross_amount, guest_discount_amount, net_booking_amount,
                company_discount_share, agent_discount_share,
                gross_commission_amount, net_commission_amount,
                commission_type, commission_rate,
                guest_discount_type, guest_discount_rate,
                discount_bear_mode, agent_discount_share_percent,
                status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");

        $stmt->execute([
            $agent['id'],
            $agent['user_id'],
            $bookingId,
            $agent['referral_code'],
            $breakdown['gross_amount'],
            $breakdown['guest_discount_amount'],
            $breakdown['net_booking_amount'],
            $breakdown['company_discount_share'],
            $breakdown['agent_discount_share'],
            $breakdown['gross_commission_amount'],
            $breakdown['net_commission_amount'],
            $rules['commission_type'],
            $rules['commission_value'],
            $rules['guest_discount_type'],
            $rules['guest_discount_value'],
            $rules['discount_bear_mode'],
            $rules['agent_discount_share_percent'],
        ]);

        return $this->pdo->lastInsertId();
    }

    public function getCommissionsByAgentId(int $agentId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT rc.*,
                   b.tour_date,
                   b.status AS booking_status,
                   b.guests,
                   SUBSTRING_INDEX(b.name, ' ', 1) AS guest_first_name,
                   COALESCE(t.tour_page_title, t.homepage_title) AS tour_title
            FROM referral_commissions rc
            INNER JOIN bookings b ON rc.booking_id = b.id
            LEFT JOIN tour_packages t ON b.tour_package_id = t.id
            WHERE rc.agent_id = ?
            ORDER BY rc.created_at DESC
        ");
        $stmt->execute([$agentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCommissionById(int $commissionId)
    {
        $stmt = $this->pdo->prepare("
            SELECT rc.*,
                   u.name AS agent_name,
                   u.email AS agent_email,
                   b.name AS guest_name,
                   b.tour_date,
                   COALESCE(t.tour_page_title, t.homepage_title) AS tour_title
            FROM referral_commissions rc
            INNER JOIN referral_agents ra ON rc.agent_id = ra.id
            INNER JOIN users u ON ra.user_id = u.id
            INNER JOIN bookings b ON rc.booking_id = b.id
            LEFT JOIN tour_packages t ON b.tour_package_id = t.id
            WHERE rc.id = ?
        ");
        $stmt->execute([$commissionId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getAllCommissions(?string $status = null, ?int $agentId = null): array
    {
        $sql = "
            SELECT rc.*,
                   u.name AS agent_name,
                   u.email AS agent_email,
                   b.name AS guest_name,
                   b.email AS guest_email,
                   b.tour_date,
                   b.status AS booking_status,
                   COALESCE(t.tour_page_title, t.homepage_title) AS tour_title,
                   inv.invoice_number,
                   inv.payment_status AS invoice_payment_status
            FROM referral_commissions rc
            INNER JOIN referral_agents ra ON rc.agent_id = ra.id
            INNER JOIN users u ON ra.user_id = u.id
            INNER JOIN bookings b ON rc.booking_id = b.id
            LEFT JOIN tour_packages t ON b.tour_package_id = t.id
            LEFT JOIN invoices inv ON inv.booking_id = b.id
            WHERE 1=1
        ";
        $params = [];

        if (!empty($status) && $status !== 'all') {
            $sql .= " AND rc.status = ?";
            $params[] = $status;
        }
        if (!empty($agentId)) {
            $sql .= " AND rc.agent_id = ?";
            $params[] = $agentId;
        }

        $sql .= " ORDER BY rc.created_at DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateCommissionStatus(int $commissionId, string $status, ?string $payoutRef = null, ?string $payoutNotes = null)
    {
        if (!in_array($status, ['pending', 'approved', 'paid', 'cancelled'], true)) {
            throw new Exception('Invalid commission status');
        }

        $paidAt = ($status === 'paid') ? date('Y-m-d H:i:s') : null;
        $stmt = $this->pdo->prepare("
            UPDATE referral_commissions
            SET status = ?,
                payout_reference = COALESCE(?, payout_reference),
                payout_notes = COALESCE(?, payout_notes),
                paid_at = CASE WHEN ? = 'paid' THEN COALESCE(paid_at, ?) ELSE paid_at END,
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$status, $payoutRef, $payoutNotes, $status, $paidAt, $commissionId]);
        return $stmt->rowCount() > 0;
    }

    public function syncStatusByBookingId(int $bookingId, string $bookingStatus): void
    {
        $settings = $this->getSettings();
        if (in_array($bookingStatus, ['accepted', 'confirmed', 'completed'], true)) {
            if (!empty($settings['auto_approve_on_booking_confirm'])) {
                $stmt = $this->pdo->prepare("
                    UPDATE referral_commissions
                    SET status = 'approved', updated_at = NOW()
                    WHERE booking_id = ? AND status = 'pending'
                ");
                $stmt->execute([$bookingId]);
            }
        } elseif (in_array($bookingStatus, ['rejected', 'cancelled'], true)) {
            $stmt = $this->pdo->prepare("
                UPDATE referral_commissions
                SET status = 'cancelled', updated_at = NOW()
                WHERE booking_id = ? AND status IN ('pending', 'approved')
            ");
            $stmt->execute([$bookingId]);
        }
    }

    public function getCommissionByBookingId(int $bookingId)
    {
        $stmt = $this->pdo->prepare("
            SELECT rc.*, u.name AS agent_name, u.email AS agent_email
            FROM referral_commissions rc
            INNER JOIN referral_agents ra ON rc.agent_id = ra.id
            INNER JOIN users u ON ra.user_id = u.id
            WHERE rc.booking_id = ?
            LIMIT 1
        ");
        $stmt->execute([$bookingId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function deleteCommissionByBookingId(int $bookingId): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM referral_commissions WHERE booking_id = ? AND status != 'paid'");
        $stmt->execute([$bookingId]);
    }
}
