<?php

namespace Plugins\servers\cpanel;

use Contracts\ServerPlugin;


class Plugin implements ServerPlugin
{

    public function metaData(): array
    {
        return [
            "title" => "cpanel",
            "version" => "1.0.0"
        ];
    }
    public function getConfigArray(): array
    {
        return [
            'hostname' => [
                "title" => "Hostname",
                "name" => "hostname",
                "type" => "text",
                "description" => "Server hostname (e.g., server.example.com)",
                "required" => true,
            ],
            'ip_address' => [
                "title" => "IP Address",
                "name" => "ip_address",
                "type" => "text",
                "description" => "Server IP address",
                "required" => true,
            ],
            'username' => [
                "title" => "Username",
                "name" => "username",
                "type" => "text",
                "description" => "WHM root username",
                "required" => true,
            ],
            'password' => [
                "title" => "Password",
                "name" => "password",
                "type" => "password",
                "description" => "WHM password",
                "required" => false,
            ],
            'api_token' => [
                "title" => "API Token",
                "name" => "api_token",
                "type" => "password",
                "description" => "WHM API Token",
                "required" => true,
            ],

        ];
    }

    public function getConfigOptions(array $config): array
    {
        return [
            'packages' => [
                'title' => 'Packages',
                'name' => 'packages',
                'type' => 'select',
                'options' => $this->listPackages($config),
                'description' => 'Select a package for the server',
                'required' => false,
            ],
        ];
    }

    //to list  packages
    public function listPackages(array $config = []): array
    {
        \Log::channel('server')->info('Listing packages for cPanel server', [
            'config_keys' => array_keys($config)
        ]);

        // If no config provided, return dummy data for now
        if (empty($config) || (empty($config['ip_address']) && empty($config['hostname']))) {
             \Log::channel('server')->warning('Missing required config for listing packages', ['config' => $config]);
            return $this->formatPackageOptions([
                [
                    'name' => 'default',
                ],
            ]);
        }

        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/listpkgs?api.version=1";

            \Log::channel('server')->info('Fetching packages from WHM', [
                'hostname' => $credentials['hostname'],
                'url' => $url,
                'username' => $credentials['username'],
                'auth_method' => !empty($credentials['api_token']) ? 'api_token' : 'password'
            ]);

            $response = $http->get($url);

            if ($response->failed()) {
                $error = "HTTP Error: {$response->status()} - Failed to fetch packages";
                \Log::channel('server')->error('Failed to fetch packages from WHM', [
                    'hostname' => $credentials['hostname'],
                    'status_code' => $response->status(),
                    'error' => $error,
                    'response_body' => $response->body()
                ]);
                throw new \Exception($error);
            }

            $data = $response->json();

            // Check for WHM API errors
            if (isset($data['metadata']) && $data['metadata']['result'] == 0) {
                $errorMessage = $data['metadata']['reason'] ?? 'Unknown WHM API error';
                \Log::channel('server')->error('WHM API error when fetching packages', [
                    'hostname' => $credentials['hostname'],
                    'error' => $errorMessage,
                    'full_response' => $data
                ]);
                throw new \Exception("WHM API Error: " . $errorMessage);
            }

            // Extract packages from the correct data structure
            if (!empty($data['data']['pkg']) && is_array($data['data']['pkg'])) {
                $packages = collect($data['data']['pkg'])->map(function ($pkg) {
                    return [
                        'name' => $pkg['name'],
                        'data' => $pkg
                    ];
                })->values()->all();

                \Log::channel('server')->info('Successfully fetched packages from WHM', [
                    'hostname' => $credentials['hostname'],
                    'package_count' => count($packages)
                ]);

                return $this->formatPackageOptions($packages);
            }

            \Log::channel('server')->warning('No packages found in WHM response', [
                'hostname' => $credentials['hostname'],
                'response_structure' => array_keys($data)
            ]);

            // Return default package if no packages found
            return $this->formatPackageOptions([
                [
                    'name' => 'default',
                ],
            ]);
        } catch (\Exception $e) {
            \Log::channel('server')->error('Error fetching packages from WHM', [
                'hostname' => $config['hostname'] ?? $config['ip_address'] ?? 'unknown',
                'error' => $e->getMessage(),
                'error_type' => get_class($e),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ]);

            // Return default package on error
            return $this->formatPackageOptions([
                [
                    'name' => 'default',
                ],
            ]);
        }
    }


    public function validateConfig(array $config): bool
    {
        $hasUsername = !empty($config['username']);
        $hasPassword = !empty($config['password']);
        $hasApiToken = !empty($config['api_token']);
        $hasHostname = !empty($config['hostname']);

        return $hasUsername && $hasHostname && ($hasPassword || $hasApiToken);
    }

    public function testConnection(array $config): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $hostname = $credentials['hostname'];
            $username = $credentials['username'];
            $password = $credentials['password'];
            $api_token = $credentials['api_token'];

            // Validate required fields
            if (empty($config['ip_address']) || empty($username)) {
                throw new \Exception('IP Address and Username are required');
            }

            if (empty($password) && empty($api_token)) {
                throw new \Exception('Password or API Token is required');
            }

            // Build WHM API URL for connection test
            $url = "https://$hostname:2087/json-api/version";

            \Log::channel('server')->info('Testing WHM connection', [
                'hostname' => $hostname,
                'url' => $url,
                'username' => $username
            ]);

            // Setup HTTP client with extended timeout for network issues
            $httpClient = $this->buildHttpClient($credentials, ['timeout' => 30, 'connect_timeout' => 10]);

            $response = $httpClient->get($url);

            if ($response->failed()) {
                $errorMessage = match ($response->status()) {
                    401 => 'Invalid username or password',
                    403 => 'Access denied',
                    404 => 'WHM not found on this server',
                    default => "Connection failed (HTTP {$response->status()})"
                };

                \Log::channel('server')->error('WHM connection test failed', [
                    'hostname' => $hostname,
                    'status_code' => $response->status(),
                    'error' => $errorMessage
                ]);

                throw new \Exception($errorMessage);
            }

            $data = $response->json();
            $version = $data['version'] ?? 'Unknown';

            \Log::channel('server')->info('WHM connection test successful', [
                'hostname' => $hostname,
                'version' => $version
            ]);

            return [
                'success' => true,
                'message' => "Successfully connected to WHM/cPanel (Version: $version)"
            ];
        } catch (\Exception $e) {
            \Log::channel('server')->error('WHM connection test exception', [
                'hostname' => $config['hostname'] ?? $config['ip_address'] ?? 'unknown',
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Build login URL for WHM access
     */
    public function buildLoginUrl(array $config): string
    {
        $ip_address = $config['ip_address'];
        $host = $config['hostname'] ?? (str_replace('.', '-', $ip_address) . '.cprapid.com');
        $user = $config['username'];
        $password = $config['password'];
        $api_token = $config['api_token'] ?? null;

        // Build WHM login URL
        $url = "https://$host:2087/json-api/create_user_session?api.version=1&user=$user&service=whostmgrd";

        // Setup HTTP client
        $httpClient = \Http::withOptions(['verify' => false, 'timeout' => 60]);

        // Use API token or password for authentication
        // if (!empty($api_token)) {
        //     $httpClient = $httpClient->withHeaders(['Authorization' => "whm $user:$api_token"]);
        // } elseif (!empty($password)) {
        $httpClient = $httpClient->withBasicAuth($user, $password);
        // } else {
        //     throw new \Exception("Either password or API token is required for WHM login");
        // }

        // Make API request
        $response = $httpClient->get($url);

        if ($response->failed()) {
            throw new \Exception("HTTP Error: {$response->status()} - Failed to create login session");
        }

        $responseData = $response->json();

        // Check for errors
        if (isset($responseData['metadata']) && $responseData['metadata']['result'] == 0) {
            $errorMessage = $responseData['metadata']['reason'] ?? 'Unknown WHM API error';
            throw new \Exception("WHM API Error: " . $errorMessage);
        }

        // Get login URL
        $loginUrl = data_get($responseData, 'data.url');
        if (!$loginUrl) {
            throw new \Exception("WHM Login failed: Login URL not found in response");
        }

        return $loginUrl;
    }

    // in every function the data would be specific config + data
    private function getWhmCredentials(array $config): array
    {
        $ip_address = $config['ip_address'];

        // Priority for hostname selection:
        // 1. Use explicit hostname from config
        // 2. Use IP address directly
        // 3. Fallback to cprapid.com format only if explicitly configured
        $hostname = $config['hostname'] ?? $ip_address;

        // Only use cprapid format if no hostname is provided and it's specifically requested
        if (empty($config['hostname']) && !empty($config['use_cprapid_format'])) {
            $hostname = str_replace('.', '-', $ip_address) . '.cprapid.com';
        }

        $username = trim($config['username']);
        $password = !empty($config['password']) ? trim($config['password']) : null;
        $api_token = !empty($config['api_token']) ? trim($config['api_token']) : null;

        \Log::channel('server')->debug('WHM credentials prepared', [
            'hostname' => $hostname,
            'ip_address' => $ip_address,
            'username' => $username,
            'has_password' => !empty($password),
            'has_api_token' => !empty($api_token)
        ]);

        return compact('hostname', 'username', 'password', 'api_token');
    }

    private function buildHttpClient(array $credentials, array $options = [])
    {
        $defaultOptions = ['verify' => false, 'timeout' => 60];
        $http = \Http::withOptions(array_merge($defaultOptions, $options));

        // Prioritize password over API token (matching buildLoginUrl behavior)
        if (!empty($credentials['password'])) {
            return $http->withBasicAuth($credentials['username'], $credentials['password']);
        }

        if (!empty($credentials['api_token'])) {
            return $http->withHeaders([
                'Authorization' => "whm {$credentials['username']}:{$credentials['api_token']}"
            ]);
        }

        throw new \Exception("Missing authentication credentials");
    }

    private function formatPackageOptions(array $packages): array
    {
        return collect($packages)->map(function ($pkg) {
            $name = $pkg['name'] ?? $pkg['title'] ?? 'default';

            return [
                'title' => $name,
                'name' => $name,
                'value' => $pkg['value'] ?? $name,
                'data' => $pkg['data'] ?? $pkg,
            ];
        })->values()->all();
    }

    public function createAccount(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);
            $url = "https://{$credentials['hostname']}:2087/json-api/createacct?api.version=1";

            // Enhanced logging for debugging
            \Log::channel('server')->info('cPanel createAccount - Starting account creation', [
                'hostname' => $credentials['hostname'],
                'username' => $data['username'],
                'domain' => $data['domain'],
                'package' => $data['package'] ?? 'default',
                'email' => $data['email'] ?? 'none'
            ]);

            $params = [
                'username' => $data['username'],
                'domain' => $data['domain'],
                'password' => $data['password'],
                'contactemail' => $data['email'] ?? '',
                'plan' => $data['package'] ?? 'default',
            ];

            // Log the API request details
            \Log::channel('server')->debug('cPanel createAccount - API request details', [
                'url' => $url,
                'params' => array_merge($params, ['password' => '[REDACTED]']) // Don't log password
            ]);

            $response = $http->asForm()->post($url, $params);

            // Log HTTP response details
            \Log::channel('server')->debug('cPanel createAccount - HTTP response', [
                'status_code' => $response->status(),
                'successful' => $response->successful(),
                'response_size' => strlen($response->body())
            ]);

            if (!$response->successful()) {
                $error = "HTTP Error {$response->status()}: " . $response->body();
                \Log::channel('server')->error('cPanel createAccount - HTTP request failed', [
                    'status_code' => $response->status(),
                    'response_body' => substr($response->body(), 0, 500) // Limit response body size
                ]);
                return ['success' => false, 'message' => $error, 'code' => $response->status()];
            }

            $result = $response->json();

            // Enhanced logging of WHM API response
            \Log::channel('server')->debug('cPanel createAccount - WHM API response', [
                'metadata_result' => data_get($result, 'metadata.result'),
                'metadata_reason' => data_get($result, 'metadata.reason'),
                'has_data' => !empty($result['data']),
                'response_keys' => array_keys($result)
            ]);

            if (data_get($result, 'metadata.result') == 1) {
                \Log::channel('server')->info('cPanel createAccount - Account created successfully', [
                    'username' => $data['username'],
                    'domain' => $data['domain']
                ]);
                return ['success' => true, 'message' => 'Account created successfully', 'code' => 200];
            }

            $errorMessage = data_get($result, 'metadata.reason', 'Account creation failed');
            \Log::channel('server')->error('cPanel createAccount - WHM API returned error', [
                'username' => $data['username'],
                'domain' => $data['domain'],
                'error_message' => $errorMessage,
                'api_result' => data_get($result, 'metadata.result'),
                'full_metadata' => $result['metadata'] ?? []
            ]);

            return ['success' => false, 'message' => $errorMessage, 'code' => 500];
        } catch (\Exception $e) {
            \Log::channel('server')->error('cPanel createAccount - Exception occurred', [
                'username' => $data['username'] ?? 'unknown',
                'domain' => $data['domain'] ?? 'unknown',
                'hostname' => $config['hostname'] ?? $config['ip_address'] ?? 'unknown',
                'exception_message' => $e->getMessage(),
                'exception_type' => get_class($e)
            ]);
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }


    public function terminateAccount(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/removeacct?api.version=1&username={$data['username']}";

            $response = $http->get($url);
            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1) {
                return ['success' => true, 'message' => 'Account terminated successfully', 'code' => 200];
            }

            return ['success' => false, 'message' => data_get($result, 'metadata.reason', 'Account termination failed'), 'code' => 500];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

    public function suspendAccount(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/suspendacct?api.version=1";
            $params = [
                'user' => $data['username'],
                'reason' => $data['reason'] ?? 'Suspended by administrator',
            ];

            $response = $http->asForm()->post($url, $params);
            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1) {
                return ['success' => true, 'message' => 'Account suspended successfully', 'code' => 200];
            }

            return ['success' => false, 'message' => data_get($result, 'metadata.reason', 'Suspension failed'), 'code' => 500];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

    public function unsuspendAccount(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/unsuspendacct?api.version=1&user={$data['username']}";

            $response = $http->get($url);
            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1) {
                return ['success' => true, 'message' => 'Account unsuspended successfully', 'code' => 200];
            }

            return ['success' => false, 'message' => data_get($result, 'metadata.reason', 'Unsuspension failed'), 'code' => 500];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

    public function changePassword(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/passwd?api.version=1";
            $params = [
                'user' => $data['username'],
                'password' => $data['new_password'],
            ];

            $response = $http->asForm()->post($url, $params);
            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1) {
                return ['success' => true, 'message' => 'Password changed successfully', 'code' => 200];
            }

            return ['success' => false, 'message' => data_get($result, 'metadata.reason', 'Password change failed'), 'code' => 500];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }




    public function changePackage(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/changepackage?api.version=1";
            $params = [
                'user' => $data['username'],
                'pkg' => $data['new_package'],
            ];

            $response = $http->asForm()->post($url, $params);
            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1) {
                return ['success' => true, 'message' => 'Package changed successfully', 'code' => 200];
            }

            return ['success' => false, 'message' => data_get($result, 'metadata.reason', 'Package change failed'), 'code' => 500];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

       public function generateServerLoginUrl(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            // Determine service based on app parameter
            $service = 'cpaneld';
            if (isset($data['app']) && ($data['app'] === 'Email_Webmail' || $data['app'] === 'webmail')) {
                $service = 'webmaild';
            }

            // Method 1: Try to create user session using WHM API
            $url = "https://{$credentials['hostname']}:2087/json-api/create_user_session";

            $params = [
                'api.version' => '1',
                'user' => $data['username'],
                'service' => $service
            ];

            $response = $http->get($url, $params);

            if ($response->successful()) {
                $responseData = $response->json();

                // Check for WHM API errors
                if (isset($responseData['metadata']) && $responseData['metadata']['result'] == 1) {
                    $loginUrl = data_get($responseData, 'data.url');
                    if ($loginUrl) {
                        // Append goto_app parameter for deep linking if provided and not webmail
                        if (!empty($data['app']) && $service !== 'webmaild') {
                            $separator = strpos($loginUrl, '?') !== false ? '&' : '?';
                            $loginUrl .= $separator . 'goto_app=' . urlencode($data['app']);
                        }
                        
                        return [
                            'success' => true,
                            'login_url' => $loginUrl,
                            'message' => 'Login URL generated successfully',
                            'code' => 200
                        ];
                    }
                }
            }

            // Method 2: Fallback to direct cPanel/Webmail URL
            $isSsl = $config['use_ssl'] ?? true;
            if ($service === 'webmaild') {
                $port = $isSsl ? '2096' : '2095';
            } else {
                $port = $isSsl ? '2083' : '2082';
            }
            
            $protocol = $isSsl ? 'https' : 'http';
            $cpanelUrl = "{$protocol}://{$credentials['hostname']}:{$port}";
            
            // Add goto_app parameter for fallback URL if not webmail
            if (!empty($data['app']) && $service !== 'webmaild') {
                $cpanelUrl .= '?goto_app=' . urlencode($data['app']);
            }

            return [
                'success' => true,
                'login_url' => $cpanelUrl,
                'message' => 'Direct URL provided (manual login required)',
                'code' => 200
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'code' => 500
            ];
        }
    }

    public function getAccountStats(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            // Get account summary/statistics from WHM
            $url = "https://{$credentials['hostname']}:2087/json-api/accountsummary?api.version=1&user={$data['username']}";

            \Log::channel('server')->info('Fetching account statistics', [
                'hostname' => $credentials['hostname'],
                'username' => $data['username'],
                'url' => $url
            ]);

            $response = $http->get($url);

            if (!$response->successful()) {
                \Log::channel('server')->error('Failed to fetch account stats - HTTP error', [
                    'status_code' => $response->status(),
                    'username' => $data['username']
                ]);
                return $this->getDefaultStats();
            }

            $result = $response->json();

            if (data_get($result, 'metadata.result') == 1 && isset($result['data']['acct'])) {
                $accountData = $result['data']['acct'][0] ?? $result['data']['acct'];

                \Log::channel('server')->info('Account statistics retrieved successfully', [
                    'username' => $data['username'],
                    'disk_used' => $accountData['diskused'] ?? 'N/A',
                    'disk_limit' => $accountData['disklimit'] ?? 'N/A'
                ]);

                return [
                    'success' => true,
                    'message' => 'Account statistics retrieved successfully',
                    'stats' => [
                        'disk_used' => $this->formatBytes($accountData['diskused'] ?? 0),
                        'disk_limit' => $this->formatBytes($accountData['disklimit'] ?? 0),
                        'disk_usage_percentage' => $this->calculateUsagePercentage($accountData['diskused'] ?? 0, $accountData['disklimit'] ?? 0),
                        'bandwidth_used' => $this->formatBytes($accountData['bwused'] ?? 0),
                        'bandwidth_limit' => $this->formatBytes($accountData['bwlimit'] ?? 0),
                        'bandwidth_usage_percentage' => $this->calculateUsagePercentage($accountData['bwused'] ?? 0, $accountData['bwlimit'] ?? 0),
                        'email_accounts' => $accountData['emailaccts'] ?? 0,
                        'email_limit' => $accountData['emailaccts_limit'] ?? 'Unlimited',
                        'databases' => $accountData['mysqldbs'] ?? 0,
                        'database_limit' => $accountData['mysqldbs_limit'] ?? 'Unlimited',
                        'subdomains' => $accountData['subdomains'] ?? 0,
                        'subdomain_limit' => $accountData['maxsub'] ?? 'Unlimited',
                        'parked_domains' => $accountData['park'] ?? 0,
                        'parked_limit' => $accountData['maxpark'] ?? 'Unlimited',
                        'addon_domains' => $accountData['addon'] ?? 0,
                        'addon_limit' => $accountData['maxaddon'] ?? 'Unlimited',
                        'last_updated' => now()->format('Y-m-d H:i:s'),
                        'account_status' => $accountData['suspended'] == 1 ? 'suspended' : 'active',
                        'plan' => $accountData['plan'] ?? 'Unknown',
                        'domain' => $accountData['domain'] ?? $data['domain'] ?? 'Unknown'
                    ],
                    'code' => 200
                ];
            }

            \Log::channel('server')->warning('Account statistics API returned no data', [
                'username' => $data['username'],
                'api_result' => data_get($result, 'metadata.result'),
                'api_reason' => data_get($result, 'metadata.reason')
            ]);

            return $this->getDefaultStats();
        } catch (\Exception $e) {
            \Log::channel('server')->error('Exception while fetching account statistics', [
                'username' => $data['username'] ?? 'unknown',
                'error' => $e->getMessage(),
                'hostname' => $config['hostname'] ?? $config['ip_address'] ?? 'unknown'
            ]);

            return $this->getDefaultStats();
        }
    }

    private function getDefaultStats(): array
    {
        return [
            'success' => false,
            'message' => 'Unable to retrieve account statistics',
            'stats' => [
                'disk_used' => 'N/A',
                'disk_limit' => 'N/A',
                'disk_usage_percentage' => 0,
                'bandwidth_used' => 'N/A',
                'bandwidth_limit' => 'N/A',
                'bandwidth_usage_percentage' => 0,
                'email_accounts' => 'N/A',
                'email_limit' => 'N/A',
                'databases' => 'N/A',
                'database_limit' => 'N/A',
                'subdomains' => 'N/A',
                'subdomain_limit' => 'N/A',
                'parked_domains' => 'N/A',
                'parked_limit' => 'N/A',
                'addon_domains' => 'N/A',
                'addon_limit' => 'N/A',
                'last_updated' => now()->format('Y-m-d H:i:s'),
                'account_status' => 'unknown',
                'plan' => 'Unknown',
                'domain' => 'Unknown'
            ],
            'code' => 500
        ];
    }

    private function formatBytes($bytes, $precision = 2): string
    {
        if ($bytes == 0 || !is_numeric($bytes))
            return '0 B';

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    private function calculateUsagePercentage($used, $limit): int
    {
        if (!is_numeric($used) || !is_numeric($limit) || $limit == 0) {
            return 0;
        }

        return min(100, round(($used / $limit) * 100));
    }

    public function getAccountCount(array $config): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);

            $url = "https://{$credentials['hostname']}:2087/json-api/listaccts?api.version=1";

            \Log::channel('server')->info('Fetching account count from WHM', [
                'hostname' => $credentials['hostname'],
                'url' => $url
            ]);

            $response = $http->get($url);

            if ($response->failed()) {
                $error = "HTTP Error: {$response->status()} - Failed to fetch account count";
                \Log::channel('server')->error('Failed to fetch account count from WHM', [
                    'hostname' => $credentials['hostname'],
                    'status_code' => $response->status(),
                    'error' => $error
                ]);
                return [
                    'success' => false,
                    'message' => $error,
                    'count' => 0
                ];
            }

            $data = $response->json();

            \Log::channel('server')->debug('WHM API response received', [
                'hostname' => $credentials['hostname'],
                'has_metadata' => isset($data['metadata']),
                'metadata_result' => $data['metadata']['result'] ?? 'unknown',
                'has_data' => isset($data['data']),
                'data_structure' => isset($data['data']) ? (is_array($data['data']) ? 'array' : gettype($data['data'])) : 'missing'
            ]);

            // Check for WHM API errors
            if (isset($data['metadata']) && $data['metadata']['result'] == 0) {
                $errorMessage = $data['metadata']['reason'] ?? 'Unknown WHM API error';
                \Log::channel('server')->error('WHM API error when fetching account count', [
                    'hostname' => $credentials['hostname'],
                    'error' => $errorMessage
                ]);
                return [
                    'success' => false,
                    'message' => "WHM API Error: " . $errorMessage,
                    'count' => 0
                ];
            }

            // Count accounts from the response
            $accountCount = 0;
            if (isset($data['data']) && is_array($data['data'])) {
                // In listaccts API, accounts are directly in data array
                $accountCount = count($data['data']);
            } elseif (isset($data['data']['acct']) && is_array($data['data']['acct'])) {
                // Alternative structure where accounts are in data.acct
                $accountCount = count($data['data']['acct']);
            }

            \Log::channel('server')->info('Successfully fetched account count from WHM', [
                'hostname' => $credentials['hostname'],
                'account_count' => $accountCount,
                'api_success' => isset($data['metadata']) && $data['metadata']['result'] == 1
            ]);

            return [
                'success' => true,
                'message' => 'Account count retrieved successfully',
                'count' => $accountCount
            ];
        } catch (\Exception $e) {
            \Log::channel('server')->error('Error fetching account count from WHM', [
                'hostname' => $config['hostname'] ?? $config['ip_address'] ?? 'unknown',
                'error' => $e->getMessage(),
                'error_type' => get_class($e)
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'count' => 0
            ];
        }
    }

    // NEW: cPanel Integration - Alias for generateServerLoginUrl for compatibility
    public function generateCpanelLoginUrl(array $config, array $data): array
    {
        return $this->generateServerLoginUrl($config, $data);
    }
    public function createEmailAccount(array $config, array $data): array
    {
        try {
            $credentials = $this->getWhmCredentials($config);
            $http = $this->buildHttpClient($credentials);
            $url = "https://{$credentials['hostname']}:2087/json-api/uapi?api.version=1";
            $params = [
                'user' => $data['username'],
                'module' => 'Email',
                'function' => 'add_pop',
                'email' => $data['email_user'],
                'password' => $data['email_password'],
                'domain' => $data['domain'],
                'quota' => $data['quota'] ?? 1024,
            ];
            $response = $http->get($url, $params);
            if ($response->failed()) {
                throw new \Exception("HTTP Error: {$response->status()} - Failed to create email account");
            }
            $result = $response->json();
            if (isset($result['metadata']['result']) && $result['metadata']['result'] == 0) {
                throw new \Exception($result['metadata']['reason'] ?? 'Unknown WHM API error');
            }
            return ['success' => true, 'message' => 'Email account created successfully', 'code' => 200];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

    public function getClientAreaFeatures($serverConfig = null, $params = []): array
    {
        $isAdmin = $params['isAdmin'] ?? false;

        $actions = [
            [
                'label' => 'Log in to cPanel',
                'icon' => 'fas fa-arrow-right',
                'action' => "openControlPanel('Cpanel_Home')",
                'type' => 'button',
            ],
            [
                'label' => 'Log in to Webmail',
                'icon' => 'fas fa-envelope',
                'action' => "openControlPanel('Email_Webmail')",
                'type' => 'button',
            ],
            [
                'label' => 'Change Password',
                'icon' => 'fas fa-key',
                'action' => 'showChangePasswordModal()',
                'type' => 'button',
            ],
        ];

        if ($isAdmin) {
            $actions[] = [
                'label' => 'Suspend Account',
                'icon' => 'fas fa-pause-circle',
                'action' => 'suspendAccount()',
                'type' => 'button',
            ];
            $actions[] = [
                'label' => 'Unsuspend Account',
                'icon' => 'fas fa-play-circle',
                'action' => 'unsuspendAccount()',
                'type' => 'button',
            ];
            $actions[] = [
                'label' => 'Terminate Account',
                'icon' => 'fas fa-trash-alt',
                'action' => 'showTerminateModal()',
                'type' => 'button',
            ];
        }

        return [
            'sidebar_actions' => $actions,
            'widgets' => [
                'usage_statistics' => true,
                'quick_shortcuts' => true,
                'quick_email' => true,
            ],
            'shortcuts' => [
                ['name' => 'Email Accounts', 'icon' => 'email', 'app' => 'Email_Accounts'],
                ['name' => 'Forwarders', 'icon' => 'forwarder', 'app' => 'Email_Forwarders'],
                ['name' => 'Autoresponders', 'icon' => 'autoresponder', 'app' => 'Email_AutoResponders'],
                ['name' => 'File Manager', 'icon' => 'filemanager', 'app' => 'FileManager_Home'],
                ['name' => 'Backup', 'icon' => 'backup', 'app' => 'Backup_Home'],
                ['name' => 'Domains', 'icon' => 'domains', 'app' => 'Domains_Main'],
                ['name' => 'Cron Jobs', 'icon' => 'cron', 'app' => 'Cron_Home'],
                ['name' => 'MySQL® Databases', 'icon' => 'mysql', 'app' => 'Database_MySQL'],
                ['name' => 'phpMyAdmin', 'icon' => 'phpmyadmin', 'app' => 'Database_phpMyAdmin'],
                ['name' => 'Awstats', 'icon' => 'stats', 'app' => 'Stats_Awstats'],
            ]
        ];
    }
}

