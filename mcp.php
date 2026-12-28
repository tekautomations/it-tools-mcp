<?php
declare(strict_types=1);

/**
 * Public, read-only MCP server at https://tekautomations.com/mcp
 *
 * Speaks MCP 2026-07-28 (stateless) and the earlier initialize-based versions.
 * Runs the same formulas as the calculators on the site. Prices come from mcp-data.json,
 * which scripts/build-mcp-data.mjs writes from src/lib, so the two can't drift apart.
 * Stores no inputs, no IP addresses and no user data.
 */

const MCP_MODERN = '2026-07-28';
const MCP_LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];
const MCP_SERVER = ['name' => 'tekautomations', 'title' => 'TekAutomations IT cost tools', 'version' => '1.3.0', 'websiteUrl' => 'https://tekautomations.com/ai-tools/'];
const MCP_SITE = 'https://tekautomations.com';
const MCP_INSTRUCTIONS = 'Free cost tools for IT teams and managed service providers: Microsoft 365 license cost and unused seats, Microsoft 365 Copilot cost and offer dates, MSP price per user, n8n vs Make vs Zapier, Power Automate licensing, automation payback, upcoming Microsoft 365 and Windows deadlines, SQL Server connection strings and errors, a T-SQL review checklist, automation recipes for home and work, and a search over step-by-step automation guides. All prices are US list prices in USD. Ask for the seat, run or hour counts you do not have instead of guessing. Never send names, email addresses, user lists, passwords, server names or code: the tools only take numbers and set choices.';
const MCP_CARD = 'ui://tekautomations/calculator.html';
const MCP_CARD_TYPE = 'text/html;profile=mcp-app';
const MCP_MAX_BODY = 32768;
const MCP_PER_CALLER = 120;  // requests a minute from one address; AI companies share addresses, so keep this roomy
const MCP_TOTAL = 900;       // requests a minute from everyone

final class McpError extends Exception {
  public int $status;
  public ?array $data;
  public function __construct(int $code, string $message, int $status = 200, ?array $data = null) {
    parent::__construct($message, $code);
    $this->status = $status;
    $this->data = $data;
  }
}

/** A problem the assistant can fix by changing its arguments. */
final class ToolInputError extends Exception {}

// ---------------------------------------------------------------- transport

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
header('Vary: Origin, Accept');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
  // Public data with no sign-in or cookies, so any real site may call it. Opaque and malformed origins may not.
  if (!preg_match('#^[a-z][a-z0-9+.-]*://[a-z0-9._:\[\]-]+$#i', $origin)) {
    mcp_send(403, ['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'Origin not allowed']]);
  }
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Allow-Methods: POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Session-Id, Last-Event-ID, Authorization');
  header('Access-Control-Max-Age: 86400');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
  http_response_code(204);
  exit;
}
if ($method !== 'POST') {
  $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
  if (($method === 'GET' || $method === 'HEAD') && strpos($accept, 'text/html') !== false) {
    header('Location: ' . MCP_SITE . '/ai-tools/', true, 302);
    exit;
  }
  header('Allow: POST, OPTIONS');
  mcp_send(405, ['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'This is an MCP server. Send JSON-RPC with POST. Setup: ' . MCP_SITE . '/ai-tools/']]);
}

if (!mcp_allow()) {
  header('Retry-After: 60');
  mcp_send(429, ['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => 'Too many requests. Try again in a minute.']]);
}

$raw = file_get_contents('php://input', false, null, 0, MCP_MAX_BODY + 1);
if ($raw === false || strlen($raw) > MCP_MAX_BODY) {
  mcp_send(413, ['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'Request is too large.']]);
}
$message = json_decode($raw, false, 24);
if (json_last_error() !== JSON_ERROR_NONE) {
  mcp_send(400, ['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error']]);
}

if (is_array($message)) {
  // Batches exist only in 2025-03-26. Answer them, with a small cap.
  if ($message === [] || count($message) > 10) {
    mcp_send(400, ['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'Send 1 to 10 messages.']]);
  }
  $answers = [];
  foreach ($message as $item) {
    [, $answer] = mcp_answer($item, true);
    if ($answer !== null) $answers[] = $answer;
  }
  if ($answers === []) mcp_send(202, null);
  mcp_send(200, $answers);
}

[$status, $answer] = mcp_answer($message, false);
mcp_send($status, $answer);

function mcp_send(int $status, $body): void {
  http_response_code($status);
  if ($body !== null) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }
  exit;
}

/** @return array{0:int,1:?array} HTTP status and JSON-RPC answer */
function mcp_answer($message, bool $batch): array {
  $id = is_object($message) ? ($message->id ?? null) : null;
  if (!is_object($message) || ($message->jsonrpc ?? null) !== '2.0' || !is_string($message->method ?? null)
      || (property_exists($message, 'id') && !is_string($id) && !is_int($id))) {
    return [400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']]];
  }
  if (!property_exists($message, 'id')) return [202, null];
  try {
    $params = $message->params ?? new stdClass();
    if (!is_object($params)) throw new McpError(-32602, 'params must be an object', 400);
    $modern = !$batch && mcp_is_modern($message->method, $params);
    $result = mcp_dispatch($message->method, $params, $modern);
    if ($modern) {
      $result['resultType'] = 'complete';
      $result['_meta'] = ($result['_meta'] ?? []) + ['io.modelcontextprotocol/serverInfo' => MCP_SERVER];
    }
    return [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new stdClass() : $result]];
  } catch (McpError $error) {
    $body = ['code' => $error->getCode(), 'message' => $error->getMessage()];
    if ($error->data !== null) $body['data'] = $error->data;
    return [$error->status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => $body]];
  } catch (Throwable $error) {
    error_log('mcp.php: ' . $error->getMessage());
    return [500, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'Internal error']]];
  }
}

/** Decides which protocol era a request belongs to, and checks it against that era's rules. */
function mcp_is_modern(string $method, object $params): bool {
  $header = trim($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '');
  $meta = $params->_meta ?? null;
  $version = is_object($meta) ? ($meta->{'io.modelcontextprotocol/protocolVersion'} ?? null) : null;
  if ($version === null && $header !== MCP_MODERN && $method !== 'server/discover') {
    if ($method !== 'initialize' && $header !== '' && !in_array($header, MCP_LEGACY, true)) mcp_bad_version($header);
    return false;
  }
  if ($header === '') throw new McpError(-32020, 'Header mismatch: MCP-Protocol-Version header is missing', 400);
  if (!is_string($version)) throw new McpError(-32602, 'Missing _meta field io.modelcontextprotocol/protocolVersion', 400);
  if ($version !== $header) throw new McpError(-32020, 'Header mismatch: MCP-Protocol-Version does not match the request body', 400);
  if ($version !== MCP_MODERN) mcp_bad_version($version);
  if (!is_object($meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null)) {
    throw new McpError(-32602, 'Missing _meta field io.modelcontextprotocol/clientCapabilities', 400);
  }
  if (($_SERVER['HTTP_MCP_METHOD'] ?? '') !== $method) throw new McpError(-32020, 'Header mismatch: Mcp-Method does not match the request body', 400);
  if ($method === 'tools/call' || $method === 'resources/read') {
    $want = $method === 'tools/call' ? ($params->name ?? null) : ($params->uri ?? null);
    $got = trim($_SERVER['HTTP_MCP_NAME'] ?? '');
    if (preg_match('/^=\?base64\?(.*)\?=$/', $got, $match)) $got = (string) base64_decode($match[1], true);
    if ($got !== $want) throw new McpError(-32020, 'Header mismatch: Mcp-Name does not match the request body', 400);
  }
  return true;
}

function mcp_bad_version(string $requested): void {
  throw new McpError(-32022, 'Unsupported protocol version', 400, [
    'supported' => array_merge([MCP_MODERN], MCP_LEGACY),
    'requested' => substr($requested, 0, 40),
  ]);
}

function mcp_dispatch(string $method, object $params, bool $modern): array {
  $cache = $modern ? ['ttlMs' => 3600000, 'cacheScope' => 'public'] : [];
  switch ($method) {
    case 'initialize':
      $asked = $params->protocolVersion ?? '';
      mcp_count('connect');
      return [
        'protocolVersion' => in_array($asked, MCP_LEGACY, true) ? $asked : MCP_LEGACY[0],
        'capabilities' => ['tools' => new stdClass(), 'resources' => new stdClass(), 'extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => [MCP_CARD_TYPE]]]],
        'serverInfo' => MCP_SERVER,
        'instructions' => MCP_INSTRUCTIONS,
      ];
    case 'server/discover':
      mcp_count('connect');
      return [
        'supportedVersions' => array_merge([MCP_MODERN], MCP_LEGACY),
        'capabilities' => ['tools' => new stdClass(), 'resources' => new stdClass(), 'extensions' => ['io.modelcontextprotocol/ui' => ['mimeTypes' => [MCP_CARD_TYPE]]]],
        'instructions' => MCP_INSTRUCTIONS,
      ] + $cache;
    case 'ping':
      if (!$modern) return [];
      break;
    case 'tools/list':
      return ['tools' => array_map('mcp_public_tool', mcp_tools())] + $cache;
    case 'tools/call':
      return mcp_call($params);
    case 'resources/list':
      return ['resources' => [mcp_card()]] + $cache;
    case 'resources/templates/list':
      return ['resourceTemplates' => []] + $cache;
    case 'resources/read':
      if (($params->uri ?? null) !== MCP_CARD) throw new McpError(-32602, 'Resource not found');
      return ['contents' => [[
        'uri' => MCP_CARD,
        'mimeType' => MCP_CARD_TYPE,
        'text' => (string) file_get_contents(__DIR__ . '/mcp-card.html'),
        '_meta' => ['ui' => ['prefersBorder' => true]],
      ]]] + $cache;
  }
  throw new McpError(-32601, 'Method not found', $modern ? 404 : 200);
}

/** The interactive result card, for assistants that can show one (the MCP Apps extension). */
function mcp_card(): array {
  return ['uri' => MCP_CARD, 'name' => 'calculator', 'title' => 'Calculator card', 'description' => 'Shows a cost result with inputs you can change.', 'mimeType' => MCP_CARD_TYPE];
}

function mcp_public_tool(array $tool): array {
  unset($tool['run']);
  return $tool;
}

function mcp_call(object $params): array {
  $name = $params->name ?? null;
  $tool = null;
  foreach (mcp_tools() as $candidate) {
    if ($candidate['name'] === $name) $tool = $candidate;
  }
  if ($tool === null) throw new McpError(-32602, 'Unknown tool');
  $args = $params->arguments ?? new stdClass();
  if (!is_object($args) && $args !== []) throw new McpError(-32602, 'arguments must be an object');
  try {
    $clean = mcp_check_args((array) $args, $tool['inputSchema']);
    [$text, $data] = $tool['run']($clean);
  } catch (ToolInputError $error) {
    return ['content' => [['type' => 'text', 'text' => $error->getMessage()]], 'isError' => true];
  }
  mcp_count($tool['name']);
  return ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $data, 'isError' => false];
}

function mcp_check_args(array $args, array $schema): array {
  $props = $schema['properties'];
  $clean = [];
  foreach ($args as $key => $value) {
    $key = (string) $key;
    if (!isset($props[$key])) {
      throw new ToolInputError('Unknown input "' . substr($key, 0, 40) . '". Use: ' . implode(', ', array_keys($props)) . '.');
    }
    if ($value === null) continue;
    $rule = $props[$key];
    if ($rule['type'] === 'boolean') {
      if (!is_bool($value)) throw new ToolInputError("$key must be true or false.");
    } elseif ($rule['type'] === 'string') {
      if (!is_string($value)) throw new ToolInputError("$key must be text.");
      if (isset($rule['enum']) && !in_array($value, $rule['enum'], true)) throw new ToolInputError("$key must be one of: " . implode(', ', $rule['enum']) . '.');
      if (isset($rule['maxLength']) && strlen($value) > $rule['maxLength'] * 4) throw new ToolInputError("$key is too long.");
    } else {
      if (is_string($value) && is_numeric($value)) $value += 0;
      if (!is_int($value) && !is_float($value)) throw new ToolInputError("$key must be a number.");
      if ($rule['type'] === 'integer' && floor((float) $value) !== (float) $value) throw new ToolInputError("$key must be a whole number.");
      if ($value < $rule['minimum'] || $value > $rule['maximum']) throw new ToolInputError("$key must be between {$rule['minimum']} and {$rule['maximum']}.");
    }
    $clean[$key] = $value;
  }
  foreach ($schema['required'] ?? [] as $key) {
    if (!isset($clean[$key])) throw new ToolInputError("$key is needed. Ask the user for it instead of guessing.");
  }
  foreach ($props as $key => $rule) {
    if (!isset($clean[$key]) && array_key_exists('default', $rule)) $clean[$key] = $rule['default'];
  }
  return $clean;
}

// ---------------------------------------------------------------- limits and counts

/** Keeps one small file per purpose in data/, which the web server refuses to serve. */
function mcp_update(string $name, callable $change) {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return null;
  $handle = @fopen("$dir/$name", 'c+');
  if ($handle === false) return null;
  flock($handle, LOCK_EX);
  $data = json_decode(stream_get_contents($handle) ?: '{}', true);
  $answer = $change(is_array($data) ? $data : []);
  rewind($handle);
  ftruncate($handle, 0);
  fwrite($handle, (string) json_encode($answer[0]));
  flock($handle, LOCK_UN);
  fclose($handle);
  return $answer[1];
}

function mcp_allow(): bool {
  $minute = intdiv(time(), 60);
  // The address is hashed with a key that is thrown away every minute, so nothing here identifies anyone.
  $allowed = mcp_update('mcp-rate.json', function (array $data) use ($minute): array {
    if (($data['minute'] ?? 0) !== $minute) $data = ['minute' => $minute, 'key' => bin2hex(random_bytes(16)), 'all' => 0, 'callers' => []];
    $caller = substr(hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $data['key']), 0, 16);
    $data['all']++;
    $data['callers'][$caller] = ($data['callers'][$caller] ?? 0) + 1;
    return [$data, $data['all'] <= MCP_TOTAL && $data['callers'][$caller] <= MCP_PER_CALLER];
  });
  return $allowed ?? true;
}

/** Daily totals only: which tool ran, never what was asked or by whom. */
function mcp_count(string $what): void {
  // The live demo on our own page is counted apart from real assistants.
  $where = ($_SERVER['HTTP_ORIGIN'] ?? '') === MCP_SITE ? 'page' : 'assistants';
  mcp_update('mcp-usage.json', function (array $data) use ($what, $where): array {
    $day = gmdate('Y-m-d');
    $data[$day][$where][$what] = ($data[$day][$where][$what] ?? 0) + 1;
    ksort($data);
    return [array_slice($data, -400, null, true), true];
  });
}

// ---------------------------------------------------------------- tools

function mcp_data(): array {
  static $data = null;
  if ($data === null) $data = json_decode((string) file_get_contents(__DIR__ . '/mcp-data.json'), true, 512, JSON_THROW_ON_ERROR);
  return $data;
}

function mcp_int(string $about, ?int $default = null, int $max = 100000): array {
  $rule = ['type' => 'integer', 'description' => $about, 'minimum' => 0, 'maximum' => $max];
  if ($default !== null) $rule['default'] = $default;
  return $rule;
}

function mcp_num(string $about, ?float $default = null, float $max = 10000000): array {
  $rule = ['type' => 'number', 'description' => $about, 'minimum' => 0, 'maximum' => $max];
  if ($default !== null) $rule['default'] = $default;
  return $rule;
}

function mcp_tool(string $name, string $title, string $about, array $props, array $required, callable $run): array {
  $schema = ['type' => 'object', 'properties' => $props, 'additionalProperties' => false];
  if ($required !== []) $schema['required'] = $required;
  return [
    'name' => $name,
    'title' => $title,
    'description' => $about,
    'inputSchema' => $schema,
  ] + (in_array($name, ['find_automation_guide', 'microsoft_365_deadlines', 'sql_connection_string', 'sql_connection_error', 'tsql_review_checklist', 'automation_recipe'], true) ? [] : ['_meta' => ['ui' => ['resourceUri' => MCP_CARD]]]) + [
    'annotations' => ['title' => $title, 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
    'run' => $run,
  ];
}

function mcp_tools(): array {
  $seat = 'seats on ';
  $unused = 'How many of those are unused: ';
  $sql = mcp_data()['connection'];
  $recipes = mcp_data()['recipes']['items'];
  return [
    mcp_tool('microsoft_365_license_cost', 'Microsoft 365 license cost and waste',
      'Prices a mix of Microsoft 365 plans at US list price, shows what unused licenses cost a year, and compares the bill before and after the July 1, 2026 price change. Use for questions about Microsoft 365 or Office 365 license cost, renewal increases, or money lost on unused licenses. Takes counts only.',
      [
        'business_basic' => mcp_int($seat . 'Business Basic', 0),
        'business_standard' => mcp_int($seat . 'Business Standard', 0),
        'business_premium' => mcp_int($seat . 'Business Premium', 0),
        'e3' => mcp_int($seat . 'Microsoft 365 E3', 0),
        'e5' => mcp_int($seat . 'Microsoft 365 E5', 0),
        'unused_business_basic' => mcp_int($unused . 'Business Basic', 0),
        'unused_business_standard' => mcp_int($unused . 'Business Standard', 0),
        'unused_business_premium' => mcp_int($unused . 'Business Premium', 0),
        'unused_e3' => mcp_int($unused . 'E3', 0),
        'unused_e5' => mcp_int($unused . 'E5', 0),
        'teams' => ['type' => 'string', 'enum' => ['with', 'none'], 'default' => 'with', 'description' => 'Plans with Teams included, or the no-Teams versions'],
        'billing' => ['type' => 'string', 'enum' => ['annual', 'monthly'], 'default' => 'annual', 'description' => 'Annual commitment paid yearly, or month to month (Business plans only)'],
      ], [], 'tool_m365'),
    mcp_tool('microsoft_365_copilot_cost', 'Microsoft 365 Copilot cost',
      'Prices adding Microsoft 365 Copilot to a Microsoft 365 plan: the Copilot Business add-on against the Business plans that include Copilot, what it costs after the first-year discount, and when the current offers end. Use when someone asks what Copilot costs for their company, which way to buy it is cheapest, or when the $18 Copilot Business price ends. US list prices, paid yearly.',
      [
        'plan' => ['type' => 'string', 'enum' => ['business_basic', 'business_standard', 'business_premium', 'e3', 'e5'], 'description' => 'The Microsoft 365 plan these people are on'],
        'copilot_seats' => mcp_int('People who get Copilot'),
        'seats' => mcp_int('Everyone on that plan, including the people who get Copilot. Leave out to price only the Copilot people.'),
      ], ['plan', 'copilot_seats'], 'tool_copilot'),
    mcp_tool('msp_price_per_user', 'MSP price per user',
      'Works out what a managed service provider should charge a client per user per month to hit a target gross margin, from tool costs and technician hours. Use when someone is quoting or checking a managed IT services contract. Costs are the monthly totals for that one client.',
      [
        'users' => mcp_int('Users the client pays for'),
        'labor_hours' => mcp_num('Technician hours a month spent on this client', null, 100000),
        'labor_rate' => mcp_num('What one technician hour costs the MSP, in dollars', null, 10000),
        'target_margin' => mcp_num('Target gross margin, in percent', 50, 95),
        'devices' => mcp_int('Managed computers and servers', 0),
        'rmm' => mcp_num('RMM cost a month, in dollars', 0),
        'psa' => mcp_num('PSA or ticketing cost a month, in dollars', 0),
        'edr' => mcp_num('EDR or MDR security cost a month, in dollars', 0),
        'backup' => mcp_num('Backup cost a month, in dollars', 0),
        'licensing' => mcp_num('Microsoft 365 and other licenses resold, cost a month in dollars', 0),
      ], ['users', 'labor_hours', 'labor_rate'], 'tool_msp'),
    mcp_tool('compare_n8n_make_zapier', 'n8n vs Make vs Zapier cost',
      'Compares monthly list prices for self-hosted n8n, n8n Cloud, Make and Zapier at a given volume. Use when someone asks which automation platform is cheapest or what theirs will cost as it grows. n8n bills per run, Make and Zapier bill per step, so both numbers matter.',
      [
        'runs' => mcp_int('Workflow runs a month', null, 1000000),
        'steps' => mcp_int('Average steps in one run', null, 1000),
        'billing' => ['type' => 'string', 'enum' => ['annual', 'monthly'], 'default' => 'annual', 'description' => 'Pay yearly or monthly'],
        'server' => ['type' => 'string', 'enum' => ['vm1', 'vm2', 'kvm1', 'kvm2'], 'default' => 'kvm1', 'description' => 'Hostinger server size for self-hosted n8n'],
        'upkeep_hours' => mcp_num('Hours a month spent looking after a self-hosted server. Leave at 0 for hosting cost only.', 0, 400),
        'upkeep_rate' => mcp_num('Dollar cost of one of those hours', 65, 10000),
      ], ['runs', 'steps'], 'tool_stack'),
    mcp_tool('power_automate_license_cost', 'Power Automate license cost',
      'Finds the cheapest valid mix of Power Automate Premium, Process and Hosted Process licenses at US list price. Use for Power Automate licensing questions, including attended and unattended desktop flows (RPA).',
      [
        'users' => mcp_int('People who need a Premium license', 0),
        'attended_bots' => mcp_int('Desktop flows a person runs while signed in', 0),
        'unattended_bots' => mcp_int('Desktop flows that run with nobody signed in', 0),
        'flows' => mcp_int('Core business flows that could each be licensed on their own', 0),
      ], [], 'tool_pa'),
    mcp_tool('automation_payback', 'Automation payback',
      'Works out how many days an automation takes to pay for itself, and the first-year net savings. Use when someone asks whether automating a task is worth the money.',
      [
        'people' => mcp_int('People who do the task'),
        'hours_saved_per_week' => mcp_num('Hours each person saves a week', null, 80),
        'hourly_cost' => mcp_num('Full cost of one work hour, in dollars', null, 10000),
        'setup_cost' => mcp_num('One-time build cost, in dollars', 0),
        'monthly_cost' => mcp_num('Software cost a month, in dollars', 0),
      ], ['people', 'hours_saved_per_week', 'hourly_cost'], 'tool_payback'),
    mcp_tool('microsoft_365_deadlines', 'Microsoft 365 deadlines',
      'Lists upcoming dates when Microsoft turns something off, ends support or ends an offer: SMTP AUTH passwords, Exchange Web Services, text message sign-in codes, Windows and SQL Server versions, Copilot pricing. Says what breaks, what to do, and links to the source. Use before answering any question about when a Microsoft change happens, because these dates move and older pages keep the old ones.',
      ['topic' => ['type' => 'string', 'description' => 'Optional. A product or feature, such as "SMTP" or "Windows Server". Leave out for every upcoming date. No personal data.', 'maxLength' => 100]],
      [], 'tool_deadlines'),
    mcp_tool('sql_connection_string', 'SQL Server connection string for .NET',
      'Builds a SQL Server or Azure SQL connection string for .NET, with the encryption settings and the NuGet packages explained. Use when someone needs a connection string for C# or moves from System.Data.SqlClient to Microsoft.Data.SqlClient. It returns placeholders: put the server, database and user in yourself, in the chat. Never send real names or a password here.',
      [
        'where' => ['type' => 'string', 'enum' => $sql['options']['where'], 'description' => 'Where SQL Server runs: the developer\'s own PC, a company server, or Azure SQL Database'],
        'sign_in' => ['type' => 'string', 'enum' => $sql['options']['signIn'], 'description' => 'How the app signs in'],
        'driver' => ['type' => 'string', 'enum' => $sql['options']['driver'], 'default' => 'mds-7', 'description' => 'mds-7: Microsoft.Data.SqlClient 7 or newer. mds-5: version 5 or 6. mds-4: version 4. sds: the older System.Data.SqlClient.'],
        'certificate' => ['type' => 'string', 'enum' => $sql['options']['certificate'], 'default' => 'self-signed', 'description' => 'self-signed is what SQL Server makes for itself when nobody installed one. trusted: from an authority the PCs trust. Ignored for Azure SQL, which is always trusted.'],
      ], ['where', 'sign_in'], 'tool_connection'),
    mcp_tool('sql_connection_error', 'SQL Server connection error',
      'Explains a common "can\'t connect to SQL Server" error and gives the steps to fix it, with Microsoft\'s source. Match the error the person sees to one of the ids yourself. Do not send the error text, because it can hold server and user names. Ids: ' . implode('; ', array_map(fn(array $error): string => "{$error['id']} = {$error['message']}", $sql['errors'])) . '.',
      ['error' => ['type' => 'string', 'enum' => array_column($sql['errors'], 'id'), 'description' => 'The id that matches the error']],
      ['error'], 'tool_connection_error'),
    mcp_tool('tsql_review_checklist', 'T-SQL review checklist',
      'Returns the mistakes to look for in a SQL Server trigger, stored procedure or script, why each one matters, the fix and Microsoft\'s source. Use before reviewing or writing T-SQL, then check the code yourself against every item and quote the line. Never send the code here.',
      ['kind' => ['type' => 'string', 'enum' => ['trigger', 'procedure', 'other'], 'description' => 'What the code is']],
      ['kind'], 'tool_tsql'),
    mcp_tool('automation_recipe', 'Automation recipe for home and work',
      'Returns one automation idea in two versions: at home (Google Home or Wyze, often with a ready script) and at work (SQL Server, .NET, Power Automate or n8n). Use when someone wants a Google Home script, or asks how a home automation habit carries over to business systems. Recipes: ' . implode('; ', array_map(fn(array $recipe): string => "{$recipe['id']} = {$recipe['title']}", $recipes)) . '.',
      ['recipe' => ['type' => 'string', 'enum' => array_column($recipes, 'id'), 'description' => 'The recipe id']],
      ['recipe'], 'tool_recipe'),
    mcp_tool('find_automation_guide', 'Find an automation guide',
      'Searches TekAutomations for step-by-step IT automation guides: Microsoft 365, Entra ID, Intune, Power Automate, n8n and AI workflows such as new-hire setup, offboarding, license cleanup, invoice approval and failure alerts. Returns titles, summaries and links.',
      ['query' => ['type' => 'string', 'description' => 'The task or product, in a few words. No personal data.', 'maxLength' => 200]],
      ['query'], 'tool_guides'),
  ];
}

function usd(float $value): string {
  return ($value < 0 ? '-$' : '$') . number_format(abs($value), 2);
}

function cents(?float $value): ?float {
  return $value === null ? null : round($value, 2);
}

function page_link(string $path, array $values): string {
  return MCP_SITE . $path . '?' . http_build_query($values + ['utm_source' => 'ai-assistant'], '', '&');
}

function plural(int $count, string $one): string {
  return number_format($count) . ' ' . $one . ($count === 1 ? '' : 's');
}

function tool_m365(array $in): array {
  $ids = ['basic' => 'business_basic', 'standard' => 'business_standard', 'premium' => 'business_premium', 'e3' => 'e3', 'e5' => 'e5'];
  $rows = [];
  $monthly = $unusedMonthly = $before = $after = 0.0;
  $seats = $unusedSeats = $business = 0;
  $link = [];
  foreach (mcp_data()['m365'] as $plan) {
    $key = $ids[$plan['id']];
    $count = (int) $in[$key];
    $idle = (int) $in["unused_$key"];
    if ($idle > $count) throw new ToolInputError("unused_$key ($idle) can't be more than $key ($count).");
    $noTeams = $in['teams'] === 'none';
    $price = $noTeams ? $plan['noTeamsAnnual'] : $plan['withTeamsAnnual'];
    if ($in['billing'] === 'monthly' && $plan['family'] === 'business') $price = $noTeams ? $plan['noTeamsMonthly'] : $plan['withTeamsMonthly'];
    $link[$plan['id']] = $count;
    if ($idle > 0) $link['unused' . ucfirst($plan['id'])] = $idle;
    $before += $count * $plan['preJulyWithTeamsAnnual'];
    $after += $count * $plan['withTeamsAnnual'];
    if ($count === 0) continue;
    $monthly += $count * $price;
    $unusedMonthly += $idle * $price;
    $seats += $count;
    $unusedSeats += $idle;
    if ($plan['family'] === 'business') $business += $count;
    $rows[] = ['plan' => $plan['label'], 'seats' => $count, 'unused' => $idle, 'price_per_seat' => $price, 'monthly' => cents($count * $price)];
  }
  if ($seats === 0) throw new ToolInputError('Give at least one seat count, such as business_standard: 25. Ask the user which plans they have.');
  if ($in['teams'] === 'none') $link['teams'] = 'none';
  if ($in['billing'] === 'monthly') $link['billing'] = 'monthly';
  $rise = ($after - $before) * 12;

  $lines = ['Microsoft 365 for ' . plural($seats, 'seat') . ': ' . usd($monthly) . ' a month, ' . usd($monthly * 12) . ' a year at US list price.'];
  foreach ($rows as $row) $lines[] = "- {$row['plan']}: {$row['seats']} x " . usd($row['price_per_seat']) . ' = ' . usd($row['monthly']) . ' a month';
  if ($unusedSeats > 0) {
    $lines[] = plural($unusedSeats, 'unused license') . ' cost ' . usd($unusedMonthly) . ' a month, ' . usd($unusedMonthly * 12) . ' a year. On an annual commitment the seat count usually only drops at renewal.';
  }
  if ($rise > 0) $lines[] = 'Same seats before and after the July 1, 2026 price change (annual plans with Teams): ' . usd($before * 12) . ' then ' . usd($after * 12) . " a year, a rise of " . usd($rise) . '.';
  if ($business > 300) $lines[] = "Business plans stop at 300 seats. This mix has $business.";
  $url = page_link('/m365-license-cost-calculator/', $link);
  $lines[] = 'Prices checked against Microsoft on ' . mcp_data()['checked'] . '. A reseller or enterprise agreement may differ.';
  $lines[] = "Same numbers, editable: $url";
  $finder = MCP_SITE . '/unused-license-finder/?utm_source=ai-assistant';
  $lines[] = "To find out which licenses are unused, this free page reads the admin center's Active users CSV in the browser and uploads nothing: $finder";
  return [implode("\n", $lines), [
    'monthly' => cents($monthly), 'annual' => cents($monthly * 12), 'seats' => $seats, 'plans' => $rows,
    'unused_seats' => $unusedSeats, 'unused_monthly' => cents($unusedMonthly), 'unused_annual' => cents($unusedMonthly * 12),
    'annual_rise_july_2026' => cents($rise), 'over_300_business_seats' => $business > 300,
    'currency' => 'USD', 'prices_checked' => mcp_data()['checked'], 'calculator_url' => $url, 'unused_license_finder_url' => $finder,
  ]];
}

function tool_copilot(array $in): array {
  $data = mcp_data()['copilot'];
  $offers = $data['offers'];
  $id = str_replace('_', '-', $in['plan']);
  $plan = array_values(array_filter($data['plans'], fn(array $item): bool => $item['id'] === $id))[0];
  $copilot = (int) $in['copilot_seats'];
  $seats = (int) ($in['seats'] ?? $copilot);
  if ($copilot < 1) throw new ToolInputError('copilot_seats must be at least 1.');
  if ($copilot > $seats) throw new ToolInputError("copilot_seats ($copilot) can't be more than seats ($seats).");
  $enterprise = $plan['family'] === 'enterprise';
  $today = gmdate('Y-m-d');
  $promo = !$enterprise && $today <= $offers['promoEnds'];
  $day = fn(string $date): string => gmdate('F j, Y', (int) strtotime("$date UTC"));

  // Each way to buy: name, first-year and later price for one person with Copilot, plan included.
  $base = $plan['monthly'];
  $later = $base + ($enterprise ? $data['enterprise'] : $data['list']);
  $ways = [];
  $bundle = $data['bundles'][$id] ?? null;
  if ($bundle !== null) $ways[] = ["{$plan['label']} with Copilot", $bundle, $bundle];
  if ($id === 'business-basic' && $today <= $offers['basicBundleEnds']) $ways[] = ['Business Basic + Copilot Business offer', $offers['basicBundle'], $later];
  $ways[] = [$enterprise ? "{$plan['label']} + Copilot add-on" : "{$plan['label']} + Copilot Business", $promo ? $base + $data['promo'] : $later, $later];

  $rest = ($seats - $copilot) * $base;
  $rows = [];
  foreach ($ways as [$name, $first, $after]) {
    $rows[] = ['way_to_buy' => $name, 'per_copilot_user' => cents((float) $first), 'monthly' => cents((float) ($rest + $copilot * $first)),
      'first_year' => cents(($rest + $copilot * $first) * 12.0), 'later_years' => cents(($rest + $copilot * $after) * 12.0)];
  }
  $best = $rows[0];
  foreach ($rows as $row) if ($row['monthly'] < $best['monthly']) $best = $row;
  $before = $seats * $base * 12.0;
  $extra = $best['first_year'] - $before;

  $url = page_link('/m365-copilot-calculator/', ['plan' => $id, 'seats' => $seats, 'copilotSeats' => $copilot, 'billing' => 'yearly',
    'copilotRate' => $promo || $enterprise ? $data['promo'] : $data['list'], 'purchase' => $bundle !== null ? 'bundle' : 'addon']);
  $lines = ["Cheapest way: {$best['way_to_buy']}, " . usd($best['per_copilot_user']) . ' a month for each Copilot user, plan included. For ' . plural($seats, 'seat') . ", $copilot with Copilot: " . usd($best['monthly']) . ' a month, ' . usd($best['first_year']) . ' in the first year.'];
  foreach ($rows as $row) $lines[] = "- {$row['way_to_buy']}: " . usd($row['first_year']) . ' first year' . ($row['later_years'] !== $row['first_year'] ? ', ' . usd($row['later_years']) . ' a year after that at list price' : '');
  $lines[] = 'Copilot adds ' . usd($extra) . ' to a ' . usd($before) . ' yearly bill for the same seats without it.';
  if ($promo) $lines[] = 'The ' . usd($data['promo']) . ' Copilot Business price (list ' . usd($data['list']) . ') needs a yearly commitment and covers the first year only. Microsoft told its resellers on December 16, 2026 that the offer runs through ' . $day($offers['promoEnds']) . '. Pages that say December 31, 2026 may predate that, so confirm the price with whoever sells you the license.';
  if ($id === 'business-basic' && $today <= $offers['basicBundleEnds']) $lines[] = 'The ' . usd($offers['basicBundle']) . ' Business Basic + Copilot offer ends ' . $day($offers['basicBundleEnds']) . '. We found no extension for that one. The linked calculator does not include it.';
  if (!$enterprise && $seats > 300) $lines[] = "Business plans and Copilot Business stop at 300 seats. This has $seats.";
  $lines[] = 'US list prices, paid yearly. Copilot prices and offer dates checked on ' . $offers['checked'] . ". Source: {$offers['source']}";
  $lines[] = "Same seats, editable: $url";
  return [implode("\n", $lines), [
    'cheapest' => $best['way_to_buy'], 'cheapest_monthly' => $best['monthly'], 'cheapest_first_year' => $best['first_year'], 'cheapest_later_years' => $best['later_years'],
    'added_by_copilot_first_year' => cents($extra), 'ways_to_buy' => $rows, 'seats' => $seats, 'copilot_seats' => $copilot,
    'copilot_business_offer_ends' => $promo ? $offers['promoEnds'] : null, 'over_300_business_seats' => !$enterprise && $seats > 300,
    'currency' => 'USD', 'prices_checked' => $offers['checked'], 'source_url' => $offers['source'], 'calculator_url' => $url,
  ]];
}

function tool_msp(array $in): array {
  $users = (int) $in['users'];
  if ($users < 1) throw new ToolInputError('users must be at least 1.');
  $tools = $in['rmm'] + $in['psa'] + $in['edr'] + $in['backup'] + $in['licensing'];
  $labor = $in['labor_hours'] * $in['labor_rate'];
  $cost = $tools + $labor;
  if ($cost <= 0) throw new ToolInputError('Total cost is $0, so there is nothing to price. Give the technician hours and tool costs for this client.');
  $price = $cost / (1 - $in['target_margin'] / 100);
  $perUser = $price / $users;
  $perDevice = $in['devices'] > 0 ? $price / $in['devices'] : null;
  $rate = $in['labor_hours'] > 0 ? ($price - $tools) / $in['labor_hours'] : null;
  if ($perUser < 100) $band = 'below';
  elseif ($perUser <= 185) $band = 'inside';
  else $band = 'above';
  $url = page_link('/msp-pricing-calculator/', [
    'seats' => $users, 'endpoints' => $in['devices'], 'rmm' => $in['rmm'], 'psa' => $in['psa'], 'edr' => $in['edr'], 'backup' => $in['backup'],
    'licensing' => $in['licensing'], 'laborHours' => $in['labor_hours'], 'laborRate' => $in['labor_rate'], 'targetMargin' => $in['target_margin'],
  ]);
  $lines = [
    'Charge ' . usd($perUser) . ' per user a month. For ' . plural($users, 'user') . ' that is ' . usd($price) . ' a month, ' . usd($price * 12) . ' a year.',
    '- Monthly cost: ' . usd($tools) . ' tools + ' . usd($labor) . ' labor = ' . usd($cost),
    '- Gross profit: ' . usd($price - $cost) . " a month at {$in['target_margin']}% margin",
  ];
  if ($perDevice !== null) $lines[] = '- Per device: ' . usd($perDevice) . ' a month';
  if ($rate !== null) $lines[] = '- Earned per technician hour, after tools: ' . usd($rate);
  $lines[] = "That is $band the \$100 to \$185 per user range TekAutomations uses for fully managed IT in 2026 (Tanner Sprague's planning estimate, not survey data).";
  if ($tools <= 0) $lines[] = 'No tool costs were given, so the real price should be higher.';
  $lines[] = 'Formula: monthly cost / (1 - margin).';
  $lines[] = "Same numbers, editable: $url";
  return [implode("\n", $lines), [
    'price_per_user' => cents($perUser), 'price_per_device' => cents($perDevice), 'monthly_price' => cents($price), 'annual_price' => cents($price * 12),
    'monthly_cost' => cents($cost), 'gross_profit' => cents($price - $cost), 'earned_per_labor_hour' => cents($rate),
    'typical_range' => $band, 'currency' => 'USD', 'calculator_url' => $url,
  ]];
}

function tier(array $tiers, int $volume): ?array {
  foreach ($tiers as $tier) if ($volume <= $tier['limit']) return $tier;
  return null;
}

function tool_stack(array $in): array {
  $data = mcp_data()['stack'];
  $runs = (int) $in['runs'];
  $steps = (int) $in['steps'];
  if ($runs < 1 || $steps < 1) throw new ToolInputError('runs and steps must both be at least 1.');
  $tasks = $runs * $steps;
  $cycle = $in['billing'];
  $server = $data['servers'][$in['server']];
  $upkeep = $in['upkeep_hours'] * $in['upkeep_rate'];
  $n8n = tier($data['n8n'], $runs);
  $core = tier($data['makeCore'], $tasks);
  $pro = tier($data['makePro'], $tasks);
  $zap = tier($data['zapierPro'], $tasks);
  $team = $tasks <= 100000 ? tier($data['zapierTeam'], max($tasks, 2000)) : null;
  $free = 'free plan';
  $sized = fn(?array $tier, string $unit): string => $tier === null ? 'over the largest listed plan, contact sales' : number_format($tier['limit']) . " $unit a month";
  $options = [
    ['Self-hosted n8n', $server['promo'] + $upkeep, $server['label'] . ', first 24 months paid upfront (' . usd($server['upfront']) . '), then ' . usd($server['renewal']) . ' a month' . ($upkeep > 0 ? ', plus ' . usd($upkeep) . ' of upkeep time' : ', upkeep time not counted')],
    ['n8n Cloud', $n8n[$cycle] ?? null, $n8n === null ? 'over 50,000 runs, contact sales' : $n8n['name']],
    ['Make Core', $tasks <= 1000 ? 0.0 : ($core[$cycle] ?? null), $tasks <= 1000 ? $free : $sized($core, 'credits')],
    ['Make Pro', $tasks <= 1000 ? 0.0 : ($pro[$cycle] ?? null), $tasks <= 1000 ? $free : $sized($pro, 'credits')],
    ['Zapier Professional', $tasks <= 100 ? 0.0 : ($zap[$cycle] ?? null), $tasks <= 100 ? $free : $sized($zap, 'tasks')],
    ['Zapier Team', $tasks <= 100 ? 0.0 : ($team[$cycle] ?? null), $tasks <= 100 ? $free : $sized($team, 'tasks')],
  ];
  $rows = array_map(fn(array $o): array => ['option' => $o[0], 'monthly' => cents($o[1] === null ? null : (float) $o[1]), 'annual' => cents($o[1] === null ? null : $o[1] * 12.0), 'plan' => $o[2]], $options);
  $priced = array_values(array_filter($rows, fn(array $row): bool => $row['monthly'] !== null));
  usort($priced, fn(array $a, array $b): int => $a['monthly'] <=> $b['monthly']);
  $best = $priced[0];
  $hosted = array_values(array_filter($priced, fn(array $row): bool => $row['option'] !== 'Self-hosted n8n'));
  $values = ['runs' => $runs, 'steps' => $steps, 'billing' => $cycle, 'vps' => $in['server']];
  if ($upkeep > 0) $values += ['opsHours' => $in['upkeep_hours'], 'opsRate' => $in['upkeep_rate'], 'includeOps' => 1];
  $url = page_link('/n8n-vs-make-vs-zapier-calculator/', $values);
  $lines = [number_format($runs) . " runs x $steps steps = " . number_format($tasks) . ' billed steps on Make and Zapier, but only ' . number_format($runs) . ' runs on n8n.'];
  $lines[] = "Lowest list price: {$best['option']} at " . usd($best['monthly']) . ' a month.';
  if ($best['option'] === 'Self-hosted n8n' && $hosted !== []) $lines[] = "Lowest with no server to look after: {$hosted[0]['option']} at " . usd($hosted[0]['monthly']) . ' a month.';
  foreach ($rows as $row) $lines[] = "- {$row['option']}: " . ($row['monthly'] === null ? 'no list price' : usd($row['monthly']) . ' a month') . " ({$row['plan']})";
  $lines[] = 'Prices checked on the vendors\' pages on ' . mcp_data()['checked'] . ", $cycle billing.";
  $lines[] = "Same numbers, editable: $url";
  return [implode("\n", $lines), [
    'billed_steps' => $tasks, 'runs' => $runs, 'cheapest' => $best['option'], 'cheapest_monthly' => $best['monthly'],
    'cheapest_without_a_server' => $hosted[0]['option'] ?? null, 'options' => $rows, 'self_hosted_renewal_monthly' => cents($server['renewal'] + $upkeep),
    'currency' => 'USD', 'prices_checked' => mcp_data()['checked'], 'calculator_url' => $url,
  ]];
}

function tool_pa(array $in): array {
  $users = (int) $in['users'];
  $attended = (int) $in['attended_bots'];
  $bots = (int) $in['unattended_bots'];
  $flows = (int) $in['flows'];
  if ($users + $attended + $bots + $flows === 0) throw new ToolInputError('Give at least one of users, attended_bots, unattended_bots or flows.');
  $seats = max($users, $attended);
  $premium = $seats * 15.0;
  $mixes = [
    ['Power Automate Premium', $premium, $bots === 0 && $seats > 0, plural($seats, 'Premium seat') . ' at $15'],
    ['Premium plus Process', $premium + $bots * 150, $seats > 0 || $bots > 0, plural($seats, 'Premium seat') . ' at $15, ' . plural($bots, 'Process bot') . ' at $150'],
    ['Premium plus Hosted Process', $premium + $bots * 215, $bots > 0, plural($seats, 'Premium seat') . ' at $15, ' . plural($bots, 'Hosted Process bot') . ' at $215, Microsoft-hosted machine included'],
    ['Process license per flow', $flows * 150.0, $flows > 0 && $bots === 0, plural($flows, 'core flow') . ' at $150. Only if each flow qualifies as one core business process'],
  ];
  $rows = [];
  foreach ($mixes as [$name, $monthly, $valid, $detail]) {
    if ($valid && $monthly > 0) $rows[] = ['mix' => $name, 'monthly' => cents((float) $monthly), 'annual' => cents($monthly * 12.0), 'detail' => $detail];
  }
  $best = $rows[0];
  foreach ($rows as $row) if ($row['monthly'] < $best['monthly']) $best = $row;
  $url = page_link('/power-automate-cost-calculator/', ['users' => $users, 'attendedBots' => $attended, 'unattendedBots' => $bots, 'flows' => $flows]);
  $lines = ["Cheapest valid mix: {$best['mix']} at " . usd($best['monthly']) . ' a month, ' . usd($best['annual']) . ' a year.'];
  foreach ($rows as $row) $lines[] = "- {$row['mix']}: " . usd($row['monthly']) . " a month ({$row['detail']})";
  $lines[] = 'Premium covers attended desktop flows. Unattended ones need Process or Hosted Process. One Process license costs the same as 10 Premium seats.';
  $lines[] = 'US list prices, paid yearly, checked on ' . mcp_data()['checked'] . '.';
  $lines[] = "Same numbers, editable: $url";
  return [implode("\n", $lines), [
    'cheapest' => $best['mix'], 'cheapest_monthly' => $best['monthly'], 'cheapest_annual' => $best['annual'], 'mixes' => $rows,
    'currency' => 'USD', 'prices_checked' => mcp_data()['checked'], 'calculator_url' => $url,
  ]];
}

function tool_payback(array $in): array {
  $hours = $in['people'] * $in['hours_saved_per_week'];
  $savings = $hours * 52 * $in['hourly_cost'];
  if ($savings <= 0) throw new ToolInputError('people, hours_saved_per_week and hourly_cost must all be above 0.');
  $cost = $in['setup_cost'] + $in['monthly_cost'] * 12;
  $days = $cost / $savings * 365;
  $url = page_link('/automation-roi-calculator/', [
    'teamSize' => $in['people'], 'hoursSavedPerWeek' => $in['hours_saved_per_week'], 'loadedRate' => $in['hourly_cost'],
    'setupCost' => $in['setup_cost'], 'monthlyToolCost' => $in['monthly_cost'],
  ]);
  $lines = [
    $cost > 0
      ? 'It pays for itself in ' . number_format($days, 1) . ' days. First-year net: ' . usd($savings - $cost) . '.'
      : 'No costs were given, so the whole ' . usd($savings) . ' a year is savings.',
    '- Hours saved: ' . number_format($hours, 1) . ' a week, worth ' . usd($savings) . ' a year',
    '- First-year cost: ' . usd($cost),
  ];
  if ($cost > $savings) $lines[] = 'It costs more than it saves in the first year.';
  $half = $cost / ($savings / 2) * 365;
  if ($cost > 0) $lines[] = 'If it only saves half the hours: ' . number_format($half, 1) . ' days.';
  $lines[] = 'Saved hours are only money if that time gets used for something else.';
  $lines[] = "Same numbers, editable: $url";
  return [implode("\n", $lines), [
    'payback_days' => $cost > 0 ? round($days, 1) : 0.0, 'annual_savings' => cents((float) $savings), 'first_year_cost' => cents((float) $cost),
    'first_year_net' => cents((float) ($savings - $cost)), 'hours_saved_per_week' => round((float) $hours, 1), 'currency' => 'USD', 'calculator_url' => $url,
  ]];
}

function mcp_words(string $text): array {
  $text = strtolower(str_replace(['office 365', 'microsoft 365', 'm365', 'o365', 'off-board', 'on-board', 'new-hire'], ['m365', 'm365', 'm365', 'm365', 'offboard', 'onboard', 'new hire'], strtolower($text)));
  $skip = ['the', 'and', 'for', 'with', 'how', 'what', 'when', 'can', 'automate', 'automation', 'automatically', 'guide', 'from', 'that', 'this', 'your', 'you', 'into', 'our', 'are', 'does', 'should', 'want', 'need', 'using', 'use'];
  $words = [];
  foreach (preg_split('/[^a-z0-9]+/', $text) ?: [] as $word) {
    if (strlen($word) < 2 || in_array($word, $skip, true)) continue;
    // Fold licenses/license, offboarding/offboard, approvals/approval.
    $words[] = strlen($word) > 4 ? preg_replace('/(ing|es|s|ed)$/', '', $word) : $word;
  }
  return array_values(array_unique($words));
}

function tool_deadlines(array $in): array {
  $data = mcp_data()['deadlines'];
  // An item stays until its last day is over in US Central time.
  $today = (new DateTimeImmutable('now', new DateTimeZone('America/Chicago')))->format('Y-m-d');
  $coming = array_values(array_filter($data['items'], fn(array $item): bool => ($item['end'] ?? $item['start']) >= $today));
  usort($coming, fn(array $a, array $b): int => strcmp($a['start'], $b['start']));
  $page = MCP_SITE . $data['path'] . '?utm_source=ai-assistant';
  $checked = "Dates checked on {$data['checked']}. Microsoft moves them, so open the source before you plan around one. This is a short list, not every Microsoft deadline.";

  // Words that fit every item say nothing about which one is wanted.
  $any = array_merge(mcp_words('microsoft 365 m365 deadline deadlines date dates upcoming next end ends ending retire retired retirement change changes support all any 2026 2027'), ['is', 'it', 'in', 'of', 'on', 'to', 'off']);
  // What people call it, against what the item says.
  $means = ['mfa' => 'sms', '2fa' => 'sms', 'multifactor' => 'sms', 'authentication' => 'auth', 'relay' => 'smtp', 'printer' => 'scanner'];
  $asked = array_map(fn(string $word): string => $means[$word] ?? $word, array_values(array_diff(mcp_words($in['topic'] ?? ''), $any)));
  $rows = $coming;
  if ($asked !== []) {
    $scores = [];
    foreach ($coming as $index => $item) {
      $name = mcp_words("{$item['title']} {$item['id']}");
      $about = mcp_words("{$item['breaks']} {$item['todo']}");
      $scores[$index] = 0;
      foreach (array_unique($asked) as $word) $scores[$index] += in_array($word, $name, true) ? 3 : (in_array($word, $about, true) ? 1 : 0);
    }
    $best = $scores === [] ? 0 : max($scores);
    $rows = $best === 0 ? [] : array_values(array_filter($coming, fn(int $index): bool => $scores[$index] === $best, ARRAY_FILTER_USE_KEY));
  }

  $found = [];
  $lines = [];
  foreach ($rows as $item) {
    $tool = isset($item['tool']) ? MCP_SITE . $item['tool']['href'] . '?utm_source=ai-assistant' : null;
    $lines[] = "{$item['when']}: {$item['title']}\nWhat breaks: {$item['breaks']}\nWhat to do: {$item['todo']}\nSource, {$item['sourceLabel']}: {$item['source']}" . ($tool !== null ? "\n{$item['tool']['label']}, free: $tool" : '');
    $found[] = ['title' => $item['title'], 'when' => $item['when'], 'starts' => $item['start'], 'ends' => $item['end'] ?? $item['start'],
      'what_breaks' => $item['breaks'], 'what_to_do' => $item['todo'], 'source_url' => $item['source'], 'free_tool_url' => $tool];
  }
  if ($coming === []) $lines[] = 'Every date on this list has passed.';
  elseif ($rows === []) $lines[] = "Nothing upcoming on this list matches that. That doesn't mean there is no deadline. On the list: " . implode('; ', array_column($coming, 'title')) . '.';
  $lines[] = "$checked\nAll dates, with a calendar feed: $page";
  return [implode("\n\n", $lines), ['deadlines' => $found, 'dates_checked' => $data['checked'], 'page_url' => $page]];
}

function site_link(string $href): string {
  return str_starts_with($href, '/') ? MCP_SITE . $href . '?utm_source=ai-assistant' : $href;
}

function tool_connection(array $in): array {
  $data = mcp_data()['connection'];
  $answer = $data['answers']["{$in['where']} {$in['sign_in']} {$in['driver']} {$in['certificate']}"];
  if (isset($answer['problem'])) throw new ToolInputError($answer['problem']);
  $notes = array_map(fn(int $at): string => $data['texts'][$at], $answer['notes']);
  $page = site_link('/sql-server-connection-string/');
  $lines = [$answer['string'], '', 'Replace the parts in capitals. NuGet: ' . implode(' and ', $answer['packages']) . '.'];
  foreach ($notes as $note) $lines[] = "- $note";
  $lines[] = "Checked against Microsoft's documentation on {$data['checked']}: " . implode(' and ', $data['sources']);
  $lines[] = "Build it with your own names, in your browser: $page";
  return [implode("\n", $lines), ['connection_string' => $answer['string'], 'packages' => $answer['packages'], 'notes' => $notes, 'source_urls' => $data['sources'], 'checked' => $data['checked'], 'page_url' => $page]];
}

function tool_connection_error(array $in): array {
  $data = mcp_data()['connection'];
  $error = array_column($data['errors'], null, 'id')[$in['error']];
  $page = site_link('/sql-server-connection-string/');
  $lines = [$error['message'], $error['means'], ''];
  foreach ($error['steps'] as $index => $step) $lines[] = ($index + 1) . ". $step";
  $lines[] = "\nSource, checked {$data['checked']}: {$error['source']}\nMore connection errors explained: $page";
  return [implode("\n", $lines), ['error' => $error['message'], 'means' => $error['means'], 'steps' => $error['steps'], 'source_url' => $error['source'], 'checked' => $data['checked'], 'page_url' => $page]];
}

function tool_tsql(array $in): array {
  $data = mcp_data()['tsql'];
  $names = ['bug' => 'Can lose or damage data', 'risk' => 'Fine until it isn\'t', 'tidy' => 'Worth fixing while you are in there'];
  $page = site_link('/tsql-checker/');
  $rules = [];
  $lines = ['Check the ' . ($in['kind'] === 'other' ? 'script' : $in['kind']) . ' against each item. Quote the line you found, and say so when nothing matches.'];
  foreach ($names as $group => $name) {
    $lines[] = "\n$name:";
    foreach ($data['rules'] as $rule) {
      if ($rule['group'] !== $group || !in_array($in['kind'], $rule['appliesTo'], true)) continue;
      $lines[] = "- {$rule['name']}. " . rtrim($rule['why'], '.') . ". Fix: {$rule['fix']} ({$rule['source']})";
      $rules[] = ['id' => $rule['id'], 'severity' => $group, 'look_for' => $rule['name'], 'why' => $rule['why'], 'fix' => $rule['fix'], 'source_url' => $rule['source']];
    }
  }
  $lines[] = "\nThis list covers common mistakes, not every one. Checked against Microsoft's documentation on {$data['checked']}.";
  $lines[] = "A checker that runs in the browser and uploads nothing: $page";
  return [implode("\n", $lines), ['kind' => $in['kind'], 'rules' => $rules, 'checked' => $data['checked'], 'page_url' => $page]];
}

function tool_recipe(array $in): array {
  $data = mcp_data()['recipes'];
  $recipe = array_column($data['items'], null, 'id')[$in['recipe']];
  ['home' => $home, 'work' => $work] = $recipe;
  $page = site_link('/automation-recipes/');
  $lines = [$recipe['title'], $recipe['summary']];
  if (preg_match('/\bI\b/', "{$home['text']} {$work['text']} " . ($work['link']['label'] ?? ''))) $lines[] = 'Written by Tanner Sprague of TekAutomations, who is the "I" below.';
  array_push($lines, "\nAt home: {$home['title']} ({$home['tool']})", $home['text']);
  foreach ($home['steps'] ?? [] as $index => $step) $lines[] = ($index + 1) . ". $step";
  if (isset($home['script'])) {
    $lines[] = "```yaml\n{$home['script']}\n```";
    $lines[] = 'Swap in the person\'s own names, exactly as Google Home shows them: ' . implode('; ', array_map(fn(array $field): string => "\"{$field['value']}\" ({$field['label']})", $home['fields'] ?? [])) . '.';
  }
  if (isset($home['link'])) $lines[] = "{$home['link']['label']}: " . site_link($home['link']['href']);
  $lines[] = "\nAt work: {$work['title']} ({$work['tool']})";
  $lines[] = $work['text'];
  if (isset($work['code'])) $lines[] = "{$work['codeLabel']}:\n```sql\n{$work['code']}\n```";
  if (isset($work['link'])) $lines[] = "{$work['link']['label']}: " . site_link($work['link']['href']);
  $sources = array_column($recipe['sources'], 'href');
  $lines[] = '';
  if ($sources !== []) $lines[] = "Sources, checked {$data['checked']}: " . implode(' ', $sources);
  $lines[] = "All recipes: $page";
  return [implode("\n", $lines), [
    'title' => $recipe['title'], 'home' => ['title' => $home['title'], 'tool' => $home['tool'], 'script' => $home['script'] ?? null, 'steps' => $home['steps'] ?? []],
    'work' => ['title' => $work['title'], 'tool' => $work['tool'], 'code' => $work['code'] ?? null, 'link' => isset($work['link']) ? site_link($work['link']['href']) : null],
    'source_urls' => $sources, 'checked' => $data['checked'], 'page_url' => $page,
  ]];
}

function tool_guides(array $in): array {
  $asked = array_slice(mcp_words($in['query']), 0, 20);
  if ($asked === []) throw new ToolInputError('Give a task or product to search for, such as "offboard a user".');
  $found = [];
  foreach (mcp_data()['guides'] as $guide) {
    $title = ' ' . implode(' ', mcp_words($guide['title'] . ' ' . $guide['path']));
    $about = ' ' . implode(' ', mcp_words($guide['summary']));
    $score = 0;
    foreach ($asked as $word) {
      if (strpos($title, " $word") !== false) $score += 3;
      elseif (strpos($about, " $word") !== false) $score += 1;
    }
    if ($score > 0) $found[] = ['score' => $score, 'title' => $guide['title'], 'summary' => $guide['summary'], 'url' => MCP_SITE . $guide['path'] . '?utm_source=ai-assistant'];
  }
  usort($found, fn(array $a, array $b): int => $b['score'] <=> $a['score']);
  $top = array_slice(array_filter($found, fn(array $row): bool => $row['score'] * 2 >= $found[0]['score']), 0, 5);
  $top = array_map(function (array $row): array { unset($row['score']); return $row; }, $top);
  if ($top === []) return ['Nothing on TekAutomations matches that. All guides: ' . MCP_SITE . '/use-cases/', ['guides' => []]];
  $lines = [];
  foreach ($top as $row) $lines[] = "{$row['title']}\n{$row['summary']}\n{$row['url']}";
  return [implode("\n\n", $lines), ['guides' => $top]];
}
