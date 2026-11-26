// Mock daemons for local billing E2E tests: FeatherWings (game), Proxmox VE (VDS), FeatherQuilld (web).
// Usage: node mock-nodes.mjs <wingsPort> <proxmoxPort> <quilldPort> <logFile>
import http from 'node:http';
import fs from 'node:fs';
const [wingsPort, pvePort, quilldPort, logFile] = process.argv.slice(2);
const log = (svc, req, body, status) => fs.appendFileSync(logFile, `${new Date().toISOString()} [${svc}] ${req.method} ${req.url} -> ${status} ${body ? body.slice(0, 300) : ''}\n`);
const readBody = (req) => new Promise((r) => { let b = ''; req.on('data', (c) => (b += c)); req.on('end', () => r(b)); });
const send = (res, status, obj) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(obj === undefined ? '' : JSON.stringify(obj)); };

// ---- FeatherWings ----
const wingsServers = {};
http.createServer(async (req, res) => {
  const body = await readBody(req);
  const u = new URL(req.url, 'http://x');
  let st = 200, out = {};
  const m = u.pathname.match(/^\/api\/servers\/([0-9a-f-]{36})(\/.*)?$/);
  if (req.method === 'POST' && u.pathname === '/api/servers') { const j = JSON.parse(body || '{}'); wingsServers[j.uuid] = { state: 'offline', installed: true }; st = 202; out = {}; }
  else if (u.pathname === '/api/system') out = { architecture: 'amd64', cpu_count: 4, kernel_version: '6.1', os: 'linux', version: '1.5.3-mock' };
  else if (m && req.method === 'DELETE' && !m[2]) { delete wingsServers[m[1]]; st = 204; out = undefined; }
  else if (m && m[2] === '/sync') { st = 204; out = undefined; }
  else if (m && m[2] === '/power') { st = 204; out = undefined; }
  else if (m && !m[2]) out = { state: wingsServers[m[1]]?.state || 'offline', is_suspended: false, utilization: { memory_bytes: 0, cpu_absolute: 0, disk_bytes: 0, state: 'offline', uptime: 0 } };
  else if (m) { st = 204; out = undefined; }
  log('wings', req, body, st); send(res, st, out);
}).listen(+wingsPort, '127.0.0.1');

// ---- Proxmox VE (api2/json) ----
const NODE = 'pve1';
const vms = { 9000: { type: 'qemu', status: 'stopped', template: 1, config: { name: 'tpl', cores: 1, memory: 512, scsi0: 'local:9000/base.qcow2,size=10G' } } };
let nextId = 5001; let upidN = 1;
const upid = (t, vmid) => `UPID:${NODE}:0000${(upidN++).toString(16)}:00000000:00000000:${t}:${vmid}:root@pam:`;
http.createServer(async (req, res) => {
  const body = await readBody(req);
  const u = new URL(req.url, 'http://x');
  let p = u.pathname.replace(/^\/api2\/(json|extjs)/, '');
  let st = 200, data = null, m;
  const params = Object.fromEntries(new URLSearchParams(body.startsWith('{') ? '' : body));
  let jbody = {}; try { if (body.startsWith('{')) jbody = JSON.parse(body); } catch {}
  const P = { ...params, ...jbody };
  if (p === '/version') data = { version: '8.3.0', release: '8.3', repoid: 'mock' };
  else if (p === '/nodes') data = [{ node: NODE, status: 'online', maxcpu: 16, maxmem: 68719476736, mem: 1073741824, cpu: 0.02, maxdisk: 1e12, disk: 1e10 }];
  else if (p === '/cluster/nextid') data = String(nextId++);
  else if (p === '/cluster/resources') data = Object.entries(vms).map(([id, v]) => ({ vmid: +id, id: `${v.type}/${id}`, type: v.type, node: NODE, status: v.status, template: v.template || 0, name: v.config.name || `vm${id}` }));
  else if (p === `/nodes/${NODE}/status`) data = { cpu: 0.02, memory: { total: 68719476736, used: 1073741824, free: 6e10 }, rootfs: { total: 1e12, used: 1e10 }, uptime: 1000 };
  else if ((m = p.match(/^\/nodes\/[^/]+\/tasks\/([^/]+)\/status$/))) data = { status: 'stopped', exitstatus: 'OK', upid: decodeURIComponent(m[1]) };
  else if ((m = p.match(/^\/nodes\/[^/]+\/tasks\/([^/]+)\/log$/))) data = [{ n: 1, t: 'TASK OK' }];
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)\/clone$/))) { const nid = +P.newid; vms[nid] = { type: m[1], status: 'stopped', config: { ...vms[+m[2]]?.config, name: P.name || P.hostname || `vm${nid}` } }; data = upid('qmclone', m[2]); }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)\/config$/))) { const v = vms[+m[2]]; if (!v) { st = 500; data = null; } else if (req.method === 'GET') data = { ...v.config, digest: 'abc' }; else { Object.assign(v.config, P); data = req.method === 'POST' ? upid('qmconfig', m[2]) : null; } }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)\/resize$/))) { const v = vms[+m[2]]; if (v && v.config[P.disk]) { const cur = /size=(\d+)G/.exec(v.config[P.disk]); const n = /^\+(\d+)G?$/.exec(P.size) ? (cur ? +cur[1] : 0) + +/^\+(\d+)/.exec(P.size)[1] : parseInt(P.size, 10); v.config[P.disk] = v.config[P.disk].replace(/size=\d+G/, `size=${n}G`); } data = req.method === 'PUT' ? null : upid('resize', m[2]); }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)\/status\/current$/))) { const v = vms[+m[2]]; if (!v) { st = 500; } else data = { status: v.status, vmid: +m[2], name: v.config.name, cpus: v.config.cores || 1, maxmem: (v.config.memory || 512) * 1048576, mem: 0, cpu: 0, uptime: v.status === 'running' ? 100 : 0, qmpstatus: v.status }; }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)\/status\/(start|stop|shutdown|reboot|reset|suspend|resume)$/))) { const v = vms[+m[2]]; if (v) v.status = ['start', 'reboot', 'reset', 'resume'].includes(m[3]) ? 'running' : 'stopped'; data = upid('qm' + m[3], m[2]); }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)\/(\d+)$/)) && req.method === 'DELETE') { delete vms[+m[2]]; data = upid('qmdestroy', m[2]); }
  else if ((m = p.match(/^\/nodes\/[^/]+\/(qemu|lxc)$/))) data = Object.entries(vms).filter(([, v]) => v.type === m[1]).map(([id, v]) => ({ vmid: +id, status: v.status, name: v.config.name, template: v.template || 0 }));
  else if ((m = p.match(/^\/nodes\/[^/]+\/storage$/))) data = [{ storage: 'local', type: 'dir', content: 'images,iso,backup,vztmpl', active: 1, total: 1e12, used: 1e10, avail: 9.9e11 }];
  else if ((m = p.match(/^\/nodes\/[^/]+\/storage\/[^/]+\/content/))) data = [];
  else if (p.startsWith('/access/ticket')) data = { ticket: 'PVE:mock', CSRFPreventionToken: 'mock', username: 'root@pam' };
  else if (p.match(/\/(firewall|agent|vncproxy|termproxy|snapshot)/)) data = req.method === 'GET' ? [] : null;
  else { st = 200; data = null; }
  log('pve', req, body, st); send(res, st, { data });
}).listen(+pvePort, '127.0.0.1');

// ---- FeatherQuilld ----
const spaces = {};
http.createServer(async (req, res) => {
  const body = await readBody(req);
  const u = new URL(req.url, 'http://x');
  let st = 200, out = {}; let m;
  if (u.pathname === '/api/system' || u.pathname === '/api/system/info') out = { version: '1.0.4-mock', os: 'linux', architecture: 'amd64', status: 'ok', healthy: true };
  else if (u.pathname === '/api/system/diagnostics') out = { checks: [{ id: 'proxy.binary', status: 'ok' }, { id: 'docker.cli', status: 'ok' }, { id: 'docker_network', status: 'ok' }, { id: 'panel', status: 'ok' }], proxy: { provider: 'caddy' } };
  else if (u.pathname === '/api/system/utilization') out = { cpu: 1, memory_used: 1, memory_total: 2 };
  else if (req.method === 'POST' && u.pathname === '/api/webspaces') { const j = JSON.parse(body || '{}'); spaces[j.uuid] = { state: 'running' }; out = { uuid: j.uuid, status: 'installed', state: 'running', backend_port: 0 }; }
  else if ((m = u.pathname.match(/^\/api\/webspaces\/([0-9a-f-]{36})$/)) && req.method === 'DELETE') { delete spaces[m[1]]; out = { ok: true }; }
  else if ((m = u.pathname.match(/^\/api\/webspaces\/([0-9a-f-]{36})\/power$/))) { const j = JSON.parse(body || '{}'); if (spaces[m[1]]) spaces[m[1]].state = j.action === 'stop' ? 'stopped' : 'running'; out = { ok: true }; }
  else if ((m = u.pathname.match(/^\/api\/webspaces\/([0-9a-f-]{36})(\/.*)?$/))) out = { uuid: m[1], state: spaces[m[1]]?.state || 'stopped', status: 'installed', ok: true };
  else out = { ok: true };
  log('quilld', req, body, st); send(res, st, out);
}).listen(+quilldPort, '127.0.0.1');
console.log('mocks up', wingsPort, pvePort, quilldPort);
