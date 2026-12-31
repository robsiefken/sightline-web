import type { AssetType } from '../model/types';

const MANUFACTURERS: [RegExp, string][] = [
  [/cisco/i, 'Cisco'],
  [/arista/i, 'Arista'],
  [/juniper/i, 'Juniper Networks'],
  [/fortinet|fortigate|fortios/i, 'Fortinet'],
  [/palo alto|pan-os/i, 'Palo Alto Networks'],
  [/aruba|hewlett[- ]packard|hp inc|procurve|laserjet|officejet|color laserjet/i, 'HP'],
  [/hpe|proliant/i, 'HPE'],
  [/dell|poweredge|optiplex|latitude/i, 'Dell'],
  [/lenovo|thinkstation|thinkcentre/i, 'Lenovo'],
  [/xerox|versalink|altalink|workcentre/i, 'Xerox'],
  [/brother/i, 'Brother'],
  [/lexmark/i, 'Lexmark'],
  [/synology|diskstation|rackstation/i, 'Synology'],
  [/ubiquiti|unifi/i, 'Ubiquiti'],
  [/axis/i, 'Axis'],
  [/siemens|desigo/i, 'Siemens'],
  [/samsung/i, 'Samsung'],
  [/hanwell/i, 'Hanwell'],
  [/pure storage|flasharray/i, 'Pure Storage'],
  [/netgear/i, 'Netgear'],
  [/linksys/i, 'Linksys'],
  [/tp-link|tplink|\beap\d+|tl-s[glsx]/i, 'TP-Link'],
  [/sophos|sfos|astaro/i, 'Sophos'],
  [/mikrotik|routeros/i, 'MikroTik'],
  [/ruckus/i, 'Ruckus'],
  [/hikvision/i, 'Hikvision'],
  [/dahua/i, 'Dahua'],
  [/canon/i, 'Canon'],
  [/ricoh/i, 'Ricoh'],
  [/kyocera/i, 'Kyocera'],
  [/epson/i, 'Epson'],
  [/apc |american power/i, 'APC'],
  [/vmware|esxi/i, 'VMware'],
  [/microsoft|windows/i, 'Microsoft'],
];

function guessManufacturer(text: string): string | null {
  for (const [re, name] of MANUFACTURERS) {
    if (re.test(text)) return name;
  }
  return null;
}

function firstMatch(text: string, re: RegExp): string | null {
  const m = text.match(re);
  return m ? m[0].replace(/[,\s]+$/, '').trim() : null;
}

export function classifySnmp(sysDescr: string, hostname = '', sysServices = 0): { type: AssetType; manufacturer: string | null; model: string | null; os: string | null; osVersion: string | null; firmware: string | null } {
  const text = sysDescr.replace(/\s+/g, ' ').trim();
  const lower = `${text} ${hostname}`.toLowerCase();
  const manufacturer = guessManufacturer(text);

  let type: AssetType = 'unknown';
  if (/laserjet|printer|officejet|deskjet|xerox|versalink|altalink|workcentre|brother|lexmark|imageclass|copier|mfp/i.test(lower)) type = 'printer';
  else if (/camera|ptz|axis q\d|hvac|bacnet|desigo|building control|environmental monitor|hanwell|smart tv|tizen|display|thermostat|access control|aero x\d|iot|sensor/i.test(lower)) type = 'iot';
  else if (/access point|aironet|c9130|c9120|unifi u6|unifi ap|wireless access|\bomada\b|\beap\d+|\blapac\d|velop/i.test(lower)) type = 'access_point';
  else if (/catalyst|switch|nexus|procurve|unifi switch|arista|eos|powerconnect|edge-?switch|dlink dgs|netgear gs\d|jetstream|tl-sg|tl-sl|tl-sx|lgs\d/i.test(lower)) type = 'switch';
  else if (/fortigate|fortios|palo alto|pan-os|firewall|router|isr\s*\d|junos|routeros|edge[- ]?router|asa\s*\d|secured appliance|sophos|sfos|astaro|xgs\s*\d|tl-er|tl-wr|archer|deco|wrt\d|linksys/i.test(lower)) type = 'router';
  else if (/windows server|server|ubuntu|debian|linux|esxi|proxmox|synology|dsm|purity|flasharray|truenas|freenas/i.test(lower)) {
    type = /synology|dsm|purity|flasharray|truenas|freenas|storage|storagetek/i.test(lower) ? 'storage' : 'server';
  } else if (sysServices && ((sysServices & 2) === 2) && !((sysServices & 4) === 4)) type = 'switch';
  else if (sysServices && ((sysServices & 4) === 4) && !((sysServices & 8) === 8)) type = 'router';

  let model: string | null = null;
  const patterns: RegExp[] = [
    /Catalyst\s+[\w-]+/i,
    /(?:C9300|C9200|C2960|C9130|C9120|ISR\s*\d{3,4}|ASA\s*\d{3,4}|CBS\d+|C1000[\w-]*|C1200[\w-]*)[\w-]*/i,
    /FortiGate[\s-]*\d+[A-Z]?/i,
    /\bPA-\d{3,5}\b/i,
    /(?:ProCurve|HP)\s+J\w+(?:\s+Switch)?(?:\s+[\w-]+)?/i,
    /Aruba\s+[\w-]+(?:\s+Switch)?(?:\s+[\w-]+)?/i,
    /Color LaserJet[\w -]{0,28}/i,
    /LaserJet[\w -]{0,28}/i,
    /VersaLink[\w -]{0,24}/i,
    /FlashArray\/\/[\w]+/i,
    /PowerEdge\s+R\d+\w*/i,
    /ProLiant\s+DL\d+\s+Gen\d+/i,
    /XGS?\s*\d{2,4}[A-Za-z]*/i,
    /(?:TP-Link|JetStream)\s+[\w-]+/i,
    /\bTL-S[GLSX][\w-]*/i,
    /(?:Linksys\s+)?(?:LGS\d+[\w-]*|LAPAC\d+[\w-]*|EAP\d+[\w-]*|Archer\s+[\w-]+)/i,
    /Q\d{3,4}[\w-]*/i,
    /Desigo\s+PXC[\w.]+/i,
    /Aero\s+X\d+/i,
  ];
  for (const re of patterns) {
    const match = firstMatch(text, re);
    if (match) { model = match; break; }
  }
  if (!model) {
    const nameMatch = firstMatch(text, /(?:Linux|Windows)[^,;]{0,20}/i);
    if (nameMatch) model = nameMatch;
  }

  let os: string | null = null;
  let osVersion: string | null = null;
  let firmware: string | null = null;
  if (/cisco ios xe/i.test(text)) { os = 'Cisco IOS XE'; osVersion = text.match(/Version\s+([\w.()-]+)/i)?.[1] ?? null; }
  else if (/cisco ios/i.test(text)) { os = 'Cisco IOS'; osVersion = text.match(/Version\s+([\w.()-]+)/i)?.[1] ?? null; }
  else if (/arista|eos/i.test(text)) { os = 'Arista EOS'; osVersion = text.match(/version\s+([\w.()-]+)/i)?.[1] ?? null; }
  else if (/nx-os/i.test(text)) { os = 'Cisco NX-OS'; osVersion = text.match(/version\s+([\w.()-]+)/i)?.[1] ?? null; }
  else if (/junos/i.test(text)) { os = 'Junos'; osVersion = text.match(/[\d]+\.[\dA-Za-z.-]+/)?.[0] ?? null; }
  else if (/sophos|sfos|astaro/i.test(text)) { os = 'Sophos Firewall OS'; firmware = text.match(/(?:SFOS|Sophos Firewall)\s*([\d.]+)/i)?.[1] ?? null; }
  else if (/procurve|hp .*switch|netswitch/i.test(text)) { os = 'HP ProCurve'; firmware = text.match(/revision\s+([\w.]+)/i)?.[1] ?? null; }
  else if (/windows server/i.test(text)) { os = 'Windows Server'; osVersion = text.match(/Windows Server(?: \d{4})?(?: Version [\w.]+)?/i)?.[0] ?? null; }
  else if (/ubuntu/i.test(text)) { os = 'Ubuntu'; osVersion = text.match(/Ubuntu[^\d]{0,3}([\d.]+(?:\s*LTS)?)/i)?.[1] ?? null; }
  else if (/synology|dsm/i.test(text)) { os = 'Synology DSM'; firmware = text.match(/DSM\s*([\d.]+)/i)?.[1] ?? null; }
  else if (/fortios|fortigate/i.test(text)) { os = 'FortiOS'; firmware = text.match(/v?(\d+\.\d+\.\d+[a-z]?)/i)?.[1] ?? null; }
  else if (/pan-os|palo alto/i.test(text)) { os = 'PAN-OS'; osVersion = text.match(/(\d+\.\d+\.\d+(?:-h\d+)?)/)?.[1] ?? null; }
  else if (/axis/i.test(text)) { os = 'AXIS OS'; firmware = text.match(/AXIS OS\s*([\d.]+)/i)?.[1] ?? null; }
  else if (/pure storage|purity|flasharray/i.test(text)) { os = 'Purity//FA'; osVersion = text.match(/Purity(?:\/\/FA)?\s*([\d.]+)/i)?.[1] ?? null; }
  if (firmware && !osVersion) osVersion = firmware;

  return { type, manufacturer, model, os, osVersion, firmware };
}

