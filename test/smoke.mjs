// Usage: node test/smoke.mjs [address]
import assert from "node:assert/strict";

const url = process.argv[2] ?? "http://127.0.0.1:8080/mcp";
let id = 0;

async function rpc(method, params = {}) {
  const response = await fetch(url, {
    method: "POST",
    headers: { "Content-Type": "application/json", Accept: "application/json, text/event-stream" },
    body: JSON.stringify({ jsonrpc: "2.0", id: ++id, method, params }),
  });
  assert.equal(response.status, 200, `${method} returned ${response.status}`);
  return response.json();
}

const call = async (name, args) => (await rpc("tools/call", { name, arguments: args })).result;
const text = (result) => result.content[0].text;

const { tools } = (await rpc("tools/list")).result;
assert.equal(tools.length, 12);
for (const tool of tools) assert.ok(tool.description.length > 40, tool.name);

const licenses = await call("microsoft_365_license_cost", {
  business_premium: 60,
  business_standard: 25,
  unused_business_premium: 11,
});
assert.match(text(licenses), /\$2,904\.00 a year/);

const sql = await call("sql_connection_string", { where: "azure-sql", sign_in: "managed-identity" });
assert.match(text(sql), /Server=/);

const bad = await call("sql_connection_string", { where: "azure-sql", sign_in: "windows", server: "db01" });
assert.equal(bad.isError, true, "a server name must be refused");

console.log(`ok: ${tools.length} tools at ${url}`);
