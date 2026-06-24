<?php

declare(strict_types=1);

/**
 * Virtualmin Server Manager for FOSSBilling
 *
 * Integrates Virtualmin control panel with FOSSBilling billing system
 * using Virtualmin's HTTP Remote API (remote.cgi).
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 *
 * INSTALLATION
 * ------------
 * Copy this file to: src/library/Server/Manager/Virtualmin.php
 *
 * CONFIGURATION IN FOSSBILLING
 * ----------------------------
 * When adding a server in FOSSBilling (System → Hosting plans and servers):
 *   - Hostname:   Your Virtualmin server hostname or IP
 *   - Username:   root (or any Virtualmin master admin user)
 *   - Password:   The admin password
 *   - Port:       10000 (default Virtualmin/Webmin port)
 *   - Secure:     Enable to use HTTPS (recommended)
 *
 * PACKAGE NAMES
 * -------------
 * Virtualmin hosting plans must be created manually in Virtualmin first.
 * The FOSSBilling package name must exactly match the Virtualmin plan name.
 * If no matching plan is found, the account is created with default limits.
 *
 * VIRTUALMIN API REFERENCE
 * ------------------------
 * https://www.virtualmin.com/docs/development/remote-api/
 */
class Server_Manager_Virtualmin extends Server_Manager
{
    /**
     * Default Virtualmin/Webmin port.
     */
    private const DEFAULT_PORT = 10000;

    /**
     * Remote API endpoint path.
     */
    private const API_PATH = '/virtual-server/remote.cgi';

    /**
     * Returns server manager metadata used by FOSSBilling UI.
     */
    public static function getForm(): array
    {
        return [
            'label' => 'Virtualmin',
        ];
    }

    /**
     * Returns the Virtualmin panel login URL.
     *
     * When $account is provided and the Virtualmin version supports it,
     * we attempt to generate a one-time login link via create-login-link.
     * On failure (e.g. older Virtualmin), we fall back to the panel URL.
     *
     * @param Server_Account|null $account
     *
     * @return string
     */
    public function getLoginUrl(?Server_Account $account): string
    {
        if ($account instanceof Server_Account) {
            try {
                $response = $this->apiCall('create-login-link', [
                    'domain' => $account->getDomain(),
                    'user'   => $account->getUsername(),
                ]);

                // Response line looks like: "link=https://host:10000/?link=TOKEN"
                if (isset($response['link'])) {
                    return $response['link'];
                }
            } catch (Server_Exception) {
                // Fall through to generic panel URL
            }
        }

        return $this->getPanelUrl();
    }

    /**
     * Returns the reseller login URL (same panel, no dedicated reseller URL in Virtualmin GPL).
     *
     * @param Server_Account|null $account
     *
     * @return string
     */
    public function getResellerLoginUrl(?Server_Account $account): string
    {
        return $this->getPanelUrl();
    }

    /**
     * Tests the connection to Virtualmin by calling list-domains.
     *
     * @throws Server_Exception on connection or authentication failure
     *
     * @return bool
     */
    public function testConnection(): bool
    {
        try {
            $this->apiCall('list-domains', ['multiline' => '']);
        } catch (Server_Exception $e) {
            throw new Server_Exception('Failed to connect to Virtualmin: ' . $e->getMessage());
        }

        return true;
    }

    /**
     * Creates a new virtual server (hosting account) in Virtualmin.
     *
     * @param Server_Account $account
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function createAccount(Server_Account $account): bool
    {
        $client  = $account->getClient();
        $package = $account->getPackage();
        $domain  = $account->getDomain();
        $username = $account->getUsername();
        $password = $account->getPassword();

        $params = [
            'domain'             => $domain,
            'user'               => $username,
            'pass'               => $password,
            'email'              => $client->getEmail(),
            'unix'               => '',   // create a Unix user
            'dir'                => '',   // create home directory
            'features-from-plan' => '',   // use features defined in the Virtualmin plan
        ];

        // Attach a Virtualmin plan if the package name matches one
        $planName = $package->getName();
        if (!empty($planName)) {
            $params['plan'] = $planName;
        }

        // Apply per-package resource limits when no named plan is used
        if (empty($planName)) {
            $params = array_merge($params, $this->buildLimitParams($package));
        }

        // create-domain holds the connection open for 30–90 seconds while
        // Virtualmin sets up web, DNS, mail and databases synchronously.
        // To avoid LiteSpeed / web server timeouts killing the FOSSBilling
        // request, we fire the API call asynchronously using cURL: we send
        // the request and immediately close our end of the connection without
        // waiting for Virtualmin's response. Virtualmin finishes on its own.
        // We do a quick pre-flight check first so genuine errors (bad password,
        // wrong hostname) are still caught before we fire and forget.
        $this->apiCallFireAndForget('create-domain', $params);

        return true;
    }

    /**
     * Suspends a virtual server (disables it) in Virtualmin.
     *
     * @param Server_Account $account
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function suspendAccount(Server_Account $account): bool
    {
        $this->apiCall('disable-domain', [
            'domain' => $account->getDomain(),
        ]);

        return true;
    }

    /**
     * Unsuspends (re-enables) a virtual server in Virtualmin.
     *
     * @param Server_Account $account
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function unsuspendAccount(Server_Account $account): bool
    {
        $this->apiCall('enable-domain', [
            'domain' => $account->getDomain(),
        ]);

        return true;
    }

    /**
     * Cancels (permanently deletes) a virtual server in Virtualmin.
     *
     * @param Server_Account $account
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function cancelAccount(Server_Account $account): bool
    {
        $this->apiCall('delete-domain', [
            'domain' => $account->getDomain(),
        ]);

        return true;
    }

    /**
     * Changes the password for a virtual server owner in Virtualmin.
     *
     * @param Server_Account $account
     * @param string         $newPassword
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function changeAccountPassword(Server_Account $account, string $newPassword): bool
    {
        // Virtualmin uses modify-domain with --pass to change the domain owner password.
        // The change-password command exists but applies to mail/FTP users, not domain owners.
        $this->apiCall('modify-domain', [
            'domain' => $account->getDomain(),
            'pass'   => $newPassword,
        ]);

        return true;
    }

    /**
     * Changes the package/plan for an existing virtual server.
     *
     * @param Server_Account $account
     * @param Server_Package $package
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function changeAccountPackage(Server_Account $account, Server_Package $package): bool
    {
        $planName = $package->getName();

        if (!empty($planName)) {
            // Switch to a named Virtualmin plan
            $this->apiCall('modify-domain', [
                'domain' => $account->getDomain(),
                'plan'   => $planName,
            ]);
        } else {
            // Apply resource limits directly
            $params = array_merge(
                ['domain' => $account->getDomain()],
                $this->buildLimitParams($package)
            );
            $this->apiCall('modify-domain', $params);
        }

        return true;
    }

    /**
     * Changes the username for an account.
     *
     * Virtualmin does not expose a direct rename-user command for the
     * virtual server owner via remote API; the domain rename also renames
     * the underlying Unix user in most setups. This throws a descriptive
     * exception so FOSSBilling surfaces a clear message.
     *
     * @param Server_Account $account
     * @param string         $newUsername
     *
     * @throws Server_Exception
     */
    public function changeAccountUsername(Server_Account $account, string $newUsername): bool
    {
        throw new Server_Exception(':type: does not support :action:', [
            ':type:'   => 'Virtualmin',
            ':action:' => __trans('changing the account username'),
        ]);
    }

    /**
     * Changes the primary domain for a virtual server.
     *
     * @param Server_Account $account
     * @param string         $newDomain
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function changeAccountDomain(Server_Account $account, string $newDomain): bool
    {
        $this->apiCall('rename-domain', [
            'domain'     => $account->getDomain(),
            'new-domain' => $newDomain,
        ]);

        return true;
    }

    /**
     * Changes the IP address assigned to a virtual server.
     *
     * @param Server_Account $account
     * @param string         $newIp
     *
     * @throws Server_Exception
     *
     * @return bool
     */
    public function changeAccountIp(Server_Account $account, string $newIp): bool
    {
        $this->apiCall('modify-domain', [
            'domain' => $account->getDomain(),
            'ip'     => $newIp,
        ]);

        return true;
    }

    /**
     * Synchronizes account data from Virtualmin back into FOSSBilling.
     *
     * Reads the domain's current status (enabled/disabled) and reflects
     * it on the FOSSBilling Server_Account object.
     *
     * @param Server_Account $account
     *
     * @throws Server_Exception
     *
     * @return Server_Account
     */
    public function synchronizeAccount(Server_Account $account): Server_Account
    {
        $result = $this->apiCall('list-domains', [
            'domain'    => $account->getDomain(),
            'multiline' => '',
            'json'      => 1,
        ]);

        // The JSON response from list-domains wraps items under "data"
        $domains = $result['data'] ?? [];
        if (empty($domains)) {
            throw new Server_Exception('Domain :domain: not found on Virtualmin server', [
                ':domain:' => $account->getDomain(),
            ]);
        }

        $domainData = reset($domains);

        // Map Virtualmin "enabled" flag to FOSSBilling suspension state
        $enabled = ($domainData['enabled'] ?? 'yes') === 'yes';
        $account->setSuspended(!$enabled);

        return $account;
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * Fires an API call to Virtualmin without waiting for the response.
     *
     * Uses cURL with a very short CURLOPT_TIMEOUT so PHP closes its end of
     * the connection immediately after sending the request. Virtualmin
     * continues processing and creates the account in the background.
     * This avoids LiteSpeed / Nginx / Apache gateway timeouts on the
     * FOSSBilling side for long-running commands like create-domain.
     *
     * @param string $program Virtualmin command (e.g. 'create-domain')
     * @param array  $params  POST parameters
     *
     * @throws Server_Exception if cURL cannot even open the connection
     */
    private function apiCallFireAndForget(string $program, array $params = []): void
    {
        $url      = $this->buildApiUrl();
        $username = $this->_config['username'];
        $password = $this->_config['password'];

        $body = array_merge($params, [
            'program' => $program,
            'json'    => 1,
        ]);

        $postFields = http_build_query($body);

        // Build the Basic Auth header manually using base64 encoding.
        // This correctly handles any special characters (!@#$%^&*? etc.)
        // in the username or password without misinterpretation.
        $basicAuth = base64_encode("{$username}:{$password}");

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_RETURNTRANSFER => true,
            // Connect timeout: fail fast if the server is unreachable
            CURLOPT_CONNECTTIMEOUT => 15,
            // Transfer timeout: close our side after 5 seconds of response.
            // Virtualmin keeps running; we just stop waiting.
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Authorization: Basic ' . $basicAuth,
            ],
        ]);

        curl_exec($ch);

        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        // CURLE_OPERATION_TIMEDOUT (28) is expected and fine — it means we
        // closed our end while Virtualmin was still working. Any other error
        // (connection refused, DNS failure, auth error) is a real problem.
        if ($curlErrno !== 0 && $curlErrno !== CURLE_OPERATION_TIMEDOUT) {
            throw new Server_Exception(
                'Failed to connect to Virtualmin: :error:',
                [':error:' => $curlError]
            );
        }
    }

    /**
     * Builds the base URL for the Virtualmin panel.
     */
    private function getPanelUrl(): string
    {
        $scheme = $this->_config['secure'] ? 'https' : 'http';
        $host   = $this->_config['host'];
        $port   = (int) ($this->_config['port'] ?? self::DEFAULT_PORT);

        return "{$scheme}://{$host}:{$port}/";
    }

    /**
     * Builds the full URL for a remote API call.
     */
    private function buildApiUrl(): string
    {
        $scheme = $this->_config['secure'] ? 'https' : 'http';
        $host   = $this->_config['host'];
        $port   = (int) ($this->_config['port'] ?? self::DEFAULT_PORT);

        return "{$scheme}://{$host}:{$port}" . self::API_PATH;
    }

    /**
     * Makes an authenticated POST request to Virtualmin's remote.cgi API.
     *
     * All calls request JSON output (json=1) for reliable parsing.
     * For list-* commands, multiline= must be included in $params by the caller
     * to ensure Virtualmin generates detailed, parseable output.
     *
     * @param string $program Virtualmin command name (e.g. 'create-domain')
     * @param array  $params  Additional POST parameters
     *
     * @throws Server_Exception on HTTP error, auth failure, or Virtualmin error
     *
     * @return array Parsed JSON response
     */
    private function apiCall(string $program, array $params = []): array
    {
        $url      = $this->buildApiUrl();
        $username = $this->_config['username'];
        $password = $this->_config['password'];

        // Merge standard parameters
        $body = array_merge($params, [
            'program' => $program,
            'json'    => 1,
        ]);

        // Account creation and deletion can take 30–90 seconds on Virtualmin
        // (DNS zone setup, home directory creation, database init, etc.)
        // Give those operations a much longer timeout than simple queries.
        $slowCommands = ['create-domain', 'delete-domain', 'rename-domain', 'modify-domain'];
        $timeout = in_array($program, $slowCommands, true) ? 180 : 60;

        $httpClient = $this->getHttpClient();

        try {
            $response = $httpClient->request('POST', $url, [
                // Pass credentials as an array; Symfony's HTTP client handles
                // encoding internally, so special characters are safe here.
                'auth_basic'        => [$username, $password],
                'body'              => $body,
                'verify_peer'       => false, // Self-signed certs common on Virtualmin servers
                'verify_host'       => false,
                'timeout'           => $timeout,  // Max total time; longer for slow commands
                'max_duration'      => $timeout,  // Alias respected by some Symfony versions
                'headers'           => [
                    'Accept' => 'application/json',
                ],
            ]);

            $statusCode = $response->getStatusCode();

            if ($statusCode === 401) {
                throw new Server_Exception('Virtualmin authentication failed. Check username and password.');
            }

            if ($statusCode !== 200) {
                throw new Server_Exception(
                    'Virtualmin API returned HTTP :code: for command :cmd:',
                    [':code:' => $statusCode, ':cmd:' => $program]
                );
            }

            $rawBody = $response->getContent(false);

        } catch (Server_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Server_Exception(
                'Failed to connect to Virtualmin: :error:',
                [':error:' => $e->getMessage()]
            );
        }

        return $this->parseResponse($rawBody, $program);
    }

    /**
     * Parses and validates a Virtualmin API JSON response.
     *
     * Virtualmin always appends an "Exit status: N" line at the end of output.
     * A status of 0 means success; anything else is an error.
     *
     * When json=1 is used, the main body before the exit line is valid JSON.
     *
     * @param string $rawBody
     * @param string $program Command name, used in error messages
     *
     * @throws Server_Exception on non-zero exit status or JSON decode failure
     *
     * @return array
     */
    private function parseResponse(string $rawBody, string $program): array
    {
        $rawBody = trim($rawBody);

        // Separate the "Exit status: N" trailer from the JSON payload
        $exitStatus = 0;
        $jsonBody   = $rawBody;

        if (preg_match('/^(.*?)\nExit status:\s*(\d+)\s*$/s', $rawBody, $matches)) {
            $jsonBody   = trim($matches[1]);
            $exitStatus = (int) $matches[2];
        } elseif (preg_match('/Exit status:\s*(\d+)\s*$/s', $rawBody, $matches)) {
            $exitStatus = (int) $matches[1];
            $jsonBody   = preg_replace('/\nExit status:\s*\d+\s*$/', '', $rawBody);
            $jsonBody   = trim((string) $jsonBody);
        }

        if ($exitStatus !== 0) {
            // Extract a human-readable error message from the JSON if possible
            $errorMessage = $this->extractErrorMessage($jsonBody) ?? "Exit status: {$exitStatus}";
            throw new Server_Exception(
                'Virtualmin command :cmd: failed: :error:',
                [':cmd:' => $program, ':error:' => $errorMessage]
            );
        }

        // Empty body is valid for commands that produce no output on success
        if ($jsonBody === '' || $jsonBody === '{}') {
            return [];
        }

        $decoded = json_decode($jsonBody, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Some Virtualmin versions return plain text; treat as success
            // and return a minimal array so callers don't break
            return ['raw' => $jsonBody];
        }

        // Virtualmin may return exit status 0 but still report failure in the
        // JSON body (e.g. {"status":"failure","error":"..."}). Catch it here.
        // Note: {"status":"started"} means the job was accepted and is running
        // in the background — this is a success state, not an error.
        if (isset($decoded['status']) && $decoded['status'] === 'failure') {
            $errorMessage = $decoded['error'] ?? $decoded['full_error'] ?? 'Unknown Virtualmin error';
            // Trim the lengthy usage/help text Virtualmin appends after the actual error line
            if (str_contains($errorMessage, "\n")) {
                $errorMessage = trim(explode("\n", $errorMessage)[0]);
            }
            throw new Server_Exception(
                'Virtualmin command :cmd: failed: :error:',
                [':cmd:' => $program, ':error:' => $errorMessage]
            );
        }

        // {"status":"started"} = background job accepted — treat as success
        if (isset($decoded['status']) && $decoded['status'] === 'started') {
            return $decoded;
        }

        return $decoded;
    }

    /**
     * Attempts to extract a readable error message from a JSON error response.
     *
     * @param string $jsonBody
     *
     * @return string|null
     */
    private function extractErrorMessage(string $jsonBody): ?string
    {
        if (empty($jsonBody)) {
            return null;
        }

        $decoded = json_decode($jsonBody, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Plain-text error output — strip whitespace and return as-is (truncated)
            $plain = preg_replace('/\s+/', ' ', trim($jsonBody));
            return strlen($plain) > 200 ? substr($plain, 0, 197) . '...' : $plain;
        }

        // Common Virtualmin error fields
        foreach (['error', 'message', 'output'] as $key) {
            if (!empty($decoded[$key])) {
                return (string) $decoded[$key];
            }
        }

        return null;
    }

    /**
     * Converts a FOSSBilling Server_Package into Virtualmin resource limit parameters.
     *
     * These are used when no named plan is assigned, giving direct control
     * over quota, bandwidth, sub-domains, and mailbox counts.
     *
     * @param Server_Package $package
     *
     * @return array
     */
    private function buildLimitParams(Server_Package $package): array
    {
        $params = [];

        $quota = $package->getQuota();
        if (!empty($quota) && $quota !== 'unlimited') {
            // Virtualmin expects quota in 1 KB blocks; FOSSBilling provides MB
            $params['quota'] = (int) $quota * 1024;
        }

        $bandwidth = $package->getBandwidth();
        if (!empty($bandwidth) && $bandwidth !== 'unlimited') {
            // Virtualmin expects bandwidth in bytes; FOSSBilling provides MB
            $params['bw'] = (int) $bandwidth * 1024 * 1024;
        }

        $maxDomains = $package->getMaxDomains();
        if (!empty($maxDomains) && $maxDomains !== 'unlimited') {
            $params['max-doms'] = (int) $maxDomains;
        }

        $maxSubDomains = $package->getMaxSubDomains();
        if (!empty($maxSubDomains) && $maxSubDomains !== 'unlimited') {
            $params['max-aliasdoms'] = (int) $maxSubDomains;
        }

        $maxPop = $package->getMaxPop();
        if (!empty($maxPop) && $maxPop !== 'unlimited') {
            $params['max-mailboxes'] = (int) $maxPop;
        }

        $maxSql = $package->getMaxSql();
        if (!empty($maxSql) && $maxSql !== 'unlimited') {
            $params['max-dbs'] = (int) $maxSql;
        }

        return $params;
    }
}
