<?php
declare(strict_types=1);

// Local use only: php -S 127.0.0.1:8080 router.php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/mcp' || $path === '/mcp/') {
  require __DIR__ . '/mcp.php';
  return true;
}
http_response_code(404);
echo 'The MCP server is at /mcp';
return true;
