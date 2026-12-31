<?php

/*
 * Namingo EPP Registrar module for FOSSBilling
 *
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Based on Generic EPP with DNSsec Registrar Module for WHMCS written in 2019 by Lilian Rudenco (info@xpanel.com)
 * Work of Lilian Rudenco is under http://opensource.org/licenses/afl-3.0.php Academic Free License (AFL 3.0)
 * https://github.com/xpanel/Generic-EPP-with-DNSsec-Registrar-Module-for-WHMCS
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

$autoload = __DIR__ . '/../../../namingo/vendor/autoload.php';

if (file_exists($autoload)) {
    require_once $autoload;
}

use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Pinga\Tembo\EppRegistryFactory;

/*
 * IIS (.se/.nu) EPP client used for the SE profile.
 *
 * Extends Tembo's SeEpp with the parts of iis-1.2 and registryLock-1.0 it lacks,
 * following the schemas in IIS's own client (github.com/dotse/epp-client):
 * domain:info with secDNS/iis/rl data, transfer without period, contact update
 * with iis:update vatno, clientDelete, registry lock and registrant change.
 *
 * The class name starts with the adapter class name on purpose: the installer
 * renames "Registrar_Adapter_EPP" per generated module, which keeps this class
 * unique when several EPP modules are installed.
 */
if (class_exists(\Pinga\Tembo\Registries\SeEpp::class) && !class_exists('Registrar_Adapter_EPP_SeClient', false)) {
    class Registrar_Adapter_EPP_SeClient extends \Pinga\Tembo\Registries\SeEpp
    {
        public const NS_DOMAIN = 'urn:ietf:params:xml:ns:domain-1.0';
        public const NS_CONTACT = 'urn:ietf:params:xml:ns:contact-1.0';
        public const NS_SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
        public const NS_IIS = 'urn:se:iis:xml:epp:iis-1.2';
        public const NS_RL = 'urn:se:iis:xml:epp:registryLock-1.0';

        /** Announce registryLock-1.0 at login (only for registrars with the IIS registry lock service). */
        public bool $registryLock = false;

        protected function addLoginExtensions(\XMLWriter $xml): void
        {
            $xml->startElement('svcExtension');
            $xml->writeElement('extURI', self::NS_SECDNS);
            $xml->writeElement('extURI', self::NS_IIS);
            if ($this->registryLock) {
                $xml->writeElement('extURI', self::NS_RL);
            }
            $xml->endElement();
        }

        private static function x($value): string
        {
            return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }

        /** Sends a <command> body; Tembo's writeRequest throws on result codes >= 2000. */
        private function seSend(string $body, string $op): \SimpleXMLElement
        {
            $clTRID = $this->prefix . '-' . $op . '-' . str_replace('.', '', (string) round(microtime(true), 3));

            return $this->writeRequest('<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0">
  <command>
' . $body . '
    <clTRID>' . self::x($clTRID) . '</clTRID>
  </command>
</epp>');
        }

        private function seResult(\SimpleXMLElement $r, array $extra = []): array
        {
            return array_merge([
                'code' => (int) $r->response->result->attributes()->code,
                'msg' => (string) $r->response->result->msg,
            ], $extra);
        }

        public function domainInfo($params = array())
        {
            if (!$this->isLoggedIn) {
                return ['code' => 2002, 'msg' => 'Command use error'];
            }

            try {
                $r = $this->seSend('    <info>
      <domain:info xmlns:domain="' . self::NS_DOMAIN . '">
        <domain:name hosts="all">' . self::x($params['domainname']) . '</domain:name>
      </domain:info>
    </info>', 'domain-info');

                $d = $r->response->resData->children(self::NS_DOMAIN)->infData;

                $status = [];
                $i = 0;
                foreach ($d->status as $e) {
                    $status[++$i] = (string) $e->attributes()->s;
                }
                $contact = [];
                $i = 0;
                foreach ($d->contact as $e) {
                    $i++;
                    $contact[$i] = ['type' => (string) $e->attributes()->type, 'id' => (string) $e];
                }
                $ns = [];
                $i = 0;
                foreach (($d->ns->hostObj ?? []) as $hostObj) {
                    $ns[++$i] = (string) $hostObj;
                }
                $host = [];
                $i = 0;
                foreach ($d->host as $h) {
                    $host[++$i] = (string) $h;
                }

                $return = [
                    'code' => (int) $r->response->result->attributes()->code,
                    'msg' => (string) $r->response->result->msg,
                    'name' => (string) $d->name,
                    'roid' => (string) $d->roid,
                    'status' => $status,
                    'registrant' => (string) $d->registrant,
                    'contact' => $contact,
                    'ns' => $ns,
                    'host' => $host,
                    'clID' => (string) $d->clID,
                    'crID' => (string) $d->crID,
                    'crDate' => (string) $d->crDate,
                    'upID' => (string) $d->upID,
                    'upDate' => (string) $d->upDate,
                    'exDate' => (string) $d->exDate,
                    'trDate' => (string) $d->trDate,
                    'authInfo' => (string) ($d->authInfo->pw ?? ''),
                    'iis' => [],
                    'rl' => [],
                ];

                if (isset($r->response->extension)) {
                    $ext = $r->response->extension;

                    $sec = $ext->children(self::NS_SECDNS)->infData ?? null;
                    if ($sec !== null && $sec->count() > 0) {
                        $dsData = [];
                        foreach ($sec->dsData ?? [] as $ds) {
                            $dsData[] = [
                                'keyTag' => (int) $ds->keyTag,
                                'alg' => (int) $ds->alg,
                                'digestType' => (int) $ds->digestType,
                                'digest' => (string) $ds->digest,
                            ];
                        }
                        if ($dsData) {
                            $return['dsData'] = $dsData;
                        }
                    }

                    $iis = $ext->children(self::NS_IIS)->infData ?? null;
                    if ($iis !== null && $iis->count() > 0) {
                        $return['iis'] = [
                            'state' => (string) $iis->state,
                            'deactDate' => (string) $iis->deactDate,
                            'delDate' => (string) $iis->delDate,
                            'relDate' => (string) $iis->relDate,
                            'clientDelete' => in_array(strtolower((string) $iis->clientDelete), ['1', 'true'], true),
                        ];
                    }

                    $rl = $ext->children(self::NS_RL)->infData ?? null;
                    if ($rl !== null && $rl->count() > 0) {
                        $return['rl'] = [
                            'locked' => in_array(strtolower((string) $rl->locked), ['1', 'true'], true),
                            'unlockedUntil' => (string) $rl->unlockedUntil,
                        ];
                    }
                }

                return $return;
            } catch (\Exception $e) {
                return ['error' => $e->getMessage()];
            }
        }

        /** IIS transfers take no period (iis-1.2 has no renew-on-transfer); other ops use the parent. */
        public function domainTransfer($params = array())
        {
            if (($params['op'] ?? '') !== 'request') {
                return parent::domainTransfer($params);
            }
            if (!$this->isLoggedIn) {
                return ['code' => 2002, 'msg' => 'Command use error'];
            }

            try {
                $r = $this->seSend('    <transfer op="request">
      <domain:transfer xmlns:domain="' . self::NS_DOMAIN . '">
        <domain:name>' . self::x($params['domainname']) . '</domain:name>
        <domain:authInfo>
          <domain:pw>' . self::x($params['authInfoPw']) . '</domain:pw>
        </domain:authInfo>
      </domain:transfer>
    </transfer>', 'domain-transfer');

                return $this->seResult($r);
            } catch (\Exception $e) {
                return ['error' => $e->getMessage()];
            }
        }

        /** Contact info including iis:infData (orgno/vatno). */
        public function contactInfoSe(string $id): array
        {
            try {
                $r = $this->seSend('    <info>
      <contact:info xmlns:contact="' . self::NS_CONTACT . '">
        <contact:id>' . self::x($id) . '</contact:id>
      </contact:info>
    </info>', 'contact-info');

                $c = $r->response->resData->children(self::NS_CONTACT)->infData;
                $postal = $c->postalInfo[0] ?? null;
                $iis = isset($r->response->extension)
                    ? ($r->response->extension->children(self::NS_IIS)->infData ?? null)
                    : null;

                return $this->seResult($r, [
                    'id' => (string) $c->id,
                    'name' => $postal ? (string) $postal->name : '',
                    'org' => $postal ? (string) $postal->org : '',
                    'orgno' => $iis ? (string) $iis->orgno : '',
                    'vatno' => $iis ? (string) $iis->vatno : '',
                ]);
            } catch (\Exception $e) {
                return ['error' => $e->getMessage()];
            }
        }

        /**
         * Updates address, phone and e-mail, plus vatno via iis:update.
         * Name/org are only sent when 'include_name' is set; a different holder is a
         * registrant change, not a contact update (see domainChangeRegistrant).
         */
        public function contactUpdate($params = array())
        {
            if (!$this->isLoggedIn) {
                return ['code' => 2002, 'msg' => 'Command use error'];
            }

            try {
                $streets = '';
                foreach (['address1', 'address2', 'address3'] as $k) {
                    if (trim((string) ($params[$k] ?? '')) !== '') {
                        $streets .= '              <contact:street>' . self::x($params[$k]) . "</contact:street>\n";
                    }
                }
                $name = '';
                if (!empty($params['include_name'])) {
                    $name = '            <contact:name>' . self::x(trim(($params['firstname'] ?? '') . ' ' . ($params['lastname'] ?? ''))) . "</contact:name>\n";
                    if (trim((string) ($params['companyname'] ?? '')) !== '') {
                        $name .= '            <contact:org>' . self::x($params['companyname']) . "</contact:org>\n";
                    }
                }
                $optional = function (string $tag, $value): string {
                    return trim((string) $value) !== ''
                        ? '              <contact:' . $tag . '>' . self::x($value) . '</contact:' . $tag . ">\n"
                        : '';
                };
                $type = (($params['type'] ?? 'loc') === 'int') ? 'int' : 'loc';

                $chg = '          <contact:postalInfo type="' . $type . '">' . "\n"
                    . $name
                    . "            <contact:addr>\n"
                    . $streets
                    . '              <contact:city>' . self::x($params['city'] ?? '') . "</contact:city>\n"
                    . $optional('sp', $params['state'] ?? '')
                    . $optional('pc', $params['postcode'] ?? '')
                    . '              <contact:cc>' . self::x(strtoupper((string) ($params['country'] ?? ''))) . "</contact:cc>\n"
                    . "            </contact:addr>\n"
                    . "          </contact:postalInfo>\n";
                if (trim((string) ($params['fullphonenumber'] ?? '')) !== '') {
                    $chg .= '          <contact:voice>' . self::x($params['fullphonenumber']) . "</contact:voice>\n";
                }
                if (trim((string) ($params['email'] ?? '')) !== '') {
                    $chg .= '          <contact:email>' . self::x($params['email']) . "</contact:email>\n";
                }

                $ext = '';
                if (trim((string) ($params['vatno'] ?? '')) !== '') {
                    $ext = '
    <extension>
      <iis:update xmlns:iis="' . self::NS_IIS . '">
        <iis:vatno>' . self::x($params['vatno']) . '</iis:vatno>
      </iis:update>
    </extension>';
                }

                $r = $this->seSend('    <update>
      <contact:update xmlns:contact="' . self::NS_CONTACT . '">
        <contact:id>' . self::x($params['id']) . '</contact:id>
        <contact:chg>
' . $chg . '        </contact:chg>
      </contact:update>
    </update>' . $ext, 'contact-update');

                return $this->seResult($r);
            } catch (\Exception $e) {
                return ['error' => $e->getMessage()];
            }
        }

        /** Holder change: point the domain at another (new) registrant contact. */
        public function domainChangeRegistrant(string $domain, string $contactId): array
        {
            return $this->domainUpdateSe($domain, '        <domain:chg>
          <domain:registrant>' . self::x($contactId) . '</domain:registrant>
        </domain:chg>', '', 'domain-update-registrant');
        }

        /** Registrar-initiated deactivation (iis:clientDelete); $clientDelete=false cancels it. */
        public function domainClientDelete(string $domain, bool $clientDelete = true, bool $atExpDate = false): array
        {
            return $this->domainUpdateSe($domain, '', '
      <iis:update xmlns:iis="' . self::NS_IIS . '">
        <iis:clientDelete atExpDate="' . ($atExpDate ? 'true' : 'false') . '">' . ($clientDelete ? '1' : '0') . '</iis:clientDelete>
      </iis:update>', 'domain-clientDelete');
        }

        /** Activates IIS registry lock; unlocking happens out of band or with the unlock password, not via EPP. */
        public function domainRegistryLock(string $domain, string $unlock = 'outofband'): array
        {
            $unlock = $unlock === 'password' ? 'password' : 'outofband';

            return $this->domainUpdateSe($domain, '', '
      <rl:lock xmlns:rl="' . self::NS_RL . '">
        <rl:unlock>' . $unlock . '</rl:unlock>
      </rl:lock>', 'domain-registryLock');
        }

        private function domainUpdateSe(string $domain, string $domainBody, string $extension, string $op): array
        {
            if (!$this->isLoggedIn) {
                return ['code' => 2002, 'msg' => 'Command use error'];
            }

            try {
                $r = $this->seSend('    <update>
      <domain:update xmlns:domain="' . self::NS_DOMAIN . '">
        <domain:name>' . self::x($domain) . '</domain:name>
' . ($domainBody !== '' ? $domainBody . "\n" : '') . '      </domain:update>
    </update>' . ($extension !== '' ? "\n    <extension>" . $extension . "\n    </extension>" : ''), $op);

                return $this->seResult($r);
            } catch (\Exception $e) {
                return ['error' => $e->getMessage()];
            }
        }
    }
}

class Registrar_Adapter_EPP extends Registrar_AdapterAbstract
{
    public $config = array();

    public function __construct(array $options)
    {
        $this->config = [
            // EPP credentials
            'clid'     => $options['clid'] ?? null,
            'pw' => $options['pw'] ?? null,

            // Connection
            'host' => $options['host'] ?? null,
            'port' => isset($options['port']) ? (int) $options['port'] : 700,

            // TLS / SSL
            'tls_version' => !empty($options['tls_version']),
            'verify_peer' => !empty($options['verify_peer']),
            'cafile'      => $options['cafile'] ?? null,
            'local_cert'    => $options['local_cert'] ?? null,
            'local_pk'     => $options['local_pk'] ?? null,
            'passphrase'  => $options['passphrase'] ?? null,

            // Registry behaviour
            'registrarprefix'      => $options['registrarprefix'] ?? '',
            'contact_postal_type'  => $options['contact_postal_type'] ?? 'int',
            'set_authinfo_on_info' => !empty($options['set_authinfo_on_info']),
            'min_data_set'         => !empty($options['min_data_set']),
            'registry_profile'     => $options['registry_profile'] ?? 'generic',
            'ns_mode'              => $options['ns_mode'] ?? 'hostObj',

            // Objects
            'login_objects' => isset($options['login_objects']) && $options['login_objects'] !== ''
                ? array_map('trim', explode(',', $options['login_objects']))
                : [],

            // Extensions
            'login_extensions' => isset($options['login_extensions']) && $options['login_extensions'] !== ''
                ? array_map('trim', explode(',', $options['login_extensions']))
                : [],

            // EURid
            'eurid_billing_contact' => $options['eurid_billing_contact'] ?? null,

            // RoTLD: client-profile field mappings, never shared holder values.
            'ro_person_type_field' => $options['ro_person_type_field'] ?? 'custom_1',
            'ro_fiscal_code_field' => $options['ro_fiscal_code_field'] ?? 'custom_2',
            'ro_registration_number_field' => $options['ro_registration_number_field'] ?? 'company_number',

            // NASK
            'pl_contact_prefix' => $options['pl_contact_prefix'] ?? null,

            // IIS (.se/.nu)
            'se_registry_lock' => in_array($options['se_registry_lock'] ?? '', ['outofband', 'password'], true)
                ? $options['se_registry_lock'] : '',
            'se_holder_change' => !empty($options['se_holder_change']),
            'se_delete_at_expiry' => !empty($options['se_delete_at_expiry']),

            'debug_log' => !empty($options['debug_log']),
            'debug_log_path' => $options['debug_log_path'] ?? (__DIR__ . '/../log'),
        ];
    }

    public function getTlds()
    {
        return array();
    }

    public static function getConfig()
    {
        $roTypeFields = ['auto' => 'Automatic: person or company'];
        $roDataFields = [
            'auto' => 'Automatic from standard client/contact fields',
            'company_vat' => 'Company VAT / fiscal code',
            'company_number' => 'Company registration number',
            'document_nr' => 'Contact identity document number',
        ];
        foreach (range(1, 20) as $number) {
            $roTypeFields['custom_' . $number] = 'Client custom field ' . $number;
            $roDataFields['custom_' . $number] = 'Client custom field ' . $number;
        }

        return [
            'label' => 'Connect FOSSBilling to any domain registry using the standard EPP protocol.',
            'form'  => [
                'host' => ['text', [
                    'label'       => 'EPP Hostname:',
                    'required'    => true,
                    'description' => 'Registry EPP endpoint hostname (e.g. epp.registry.tld).',
                ]],

                'port' => ['text', [
                    'label'       => 'EPP Port:',
                    'required'    => true,
                    'default'     => '700',
                    'description' => 'TCP port used by the registry (700 is the standard EPP port, but some registries use a different value).',
                ]],

                'tls_version' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label'        => 'Prefer TLS 1.3:',
                    'description'  => 'Use TLS 1.3 when available; falls back to older TLS if the registry does not support it.',
                ]],

                'verify_peer' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label'        => 'Verify TLS Certificate:',
                    'description'  => 'Validate the registry server certificate (recommended). Disable only for test environments.',
                ]],

                'cafile' => ['text', [
                    'label'       => 'CA Bundle Path',
                    'required'    => false,
                    'default'     => '',
                    'description' => 'Path to a CA bundle file used to verify the registry certificate (required when “Verify TLS Certificate” is enabled).',
                ]],

                'local_cert' => ['text', [
                    'label'       => 'Client Certificate (PEM)',
                    'required'    => true,
                    'default'     => 'cert.pem',
                    'description' => 'Path to your registrar client certificate in PEM format.',
                ]],

                'local_pk' => ['text', [
                    'label'       => 'Client Private Key',
                    'required'    => true,
                    'default'     => 'key.pem',
                    'description' => 'Path to your private key file (PEM).',
                ]],

                'passphrase' => ['password', [
                    'label'          => 'Private Key Passphrase',
                    'required'       => false,
                    'default'        => '',
                    'renderPassword' => true,
                    'description'    => 'Passphrase for the private key (leave blank if the key is not encrypted).',
                ]],

                'clid' => ['text', [
                    'label'       => 'Client ID (clID)',
                    'required'    => true,
                    'description' => 'Registrar identifier provided by the registry.',
                ]],

                'pw' => ['password', [
                    'label'          => 'Client Password',
                    'required'       => true,
                    'renderPassword' => true,
                    'description'    => 'EPP login password provided by the registry.',
                ]],

                'registrarprefix' => ['text', [
                    'label'       => 'Object ID Prefix',
                    'required'    => true,
                    'description' => 'Prefix used when generating registry object IDs (contacts/hosts). Use the value required by the registry, if any.',
                ]],

                'contact_postal_type' => ['select', [
                    'label'        => 'Contact Postal Address Type',
                    'required'     => true,
                    'default'      => 'int',
                    'multiOptions' => [
                        'int' => 'Internationalized (int)',
                        'loc' => 'Localized (loc)',
                    ],
                    'description'  => 'EPP postalInfo type used when creating contacts. Use int unless the registry specifically requires loc.',
                ]],

                'registry_profile' => ['select', [
                    'label'        => 'Registry Profile',
                    'required'     => true,
                    'default'      => 'generic',
                    'multiOptions' => [
                        'generic' => 'generic',
                        'EU'      => 'EU',
                        'FR'      => 'FR',
                        'GE'      => 'GE',
                        'HR'      => 'HR',
                        'LV'      => 'LV',
                        'MX'      => 'MX',
                        'PL'      => 'PL',
                        'PT'      => 'PT',
                        'RO'      => 'RO',
                        'SE'      => 'SE',
                        'SI'      => 'SI',
                        'SWITCH'  => 'SWITCH',
                        'UA'      => 'UA',
                        'VRSN'    => 'VRSN',
                    ],
                    'description'  => 'Select the registry profile matching the registry implementation. List of profiles: https://github.com/getnamingo/fossbilling-epp-registrar',
                ]],

                'ns_mode' => ['select', [
                    'label'        => 'Nameserver Mode',
                    'required'     => true,
                    'default'      => 'hostObj',
                    'multiOptions' => [
                        'hostObj'  => 'hostObj',
                        'hostAttr' => 'hostAttr',
                    ],
                    'description'  => 'hostObj uses EPP host objects (default). hostAttr embeds nameservers in domain commands and disables DomainX glue hostname management.',
                ]],

                'set_authinfo_on_info' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label'        => 'Set AuthInfo on Request',
                    'description'  => 'Enable if the registry does not return the transfer code on domain info and requires setting it manually first.',
                ]],

                'login_objects' => ['textarea', [
                    'label'       => 'EPP Login Objects',
                    'required'    => false,
                    'default'     => 'urn:ietf:params:xml:ns:domain-1.0, urn:ietf:params:xml:ns:contact-1.0, urn:ietf:params:xml:ns:host-1.0',
                    'description' =>
                        "Comma-separated EPP login object URIs.\n" .
                        "Example: urn:ietf:params:xml:ns:domain-1.0, urn:ietf:params:xml:ns:contact-1.0, urn:ietf:params:xml:ns:host-1.0",
                ]],

                'login_extensions' => ['textarea', [
                    'label'       => 'EPP Login Extensions',
                    'required'    => false,
                    'default'     => 'urn:ietf:params:xml:ns:secDNS-1.1, urn:ietf:params:xml:ns:rgp-1.0',
                    'description' =>
                        "Comma-separated EPP login extension URIs.\n" .
                        "Example: urn:ietf:params:xml:ns:secDNS-1.1, urn:ietf:params:xml:ns:rgp-1.0",
                ]],

                'min_data_set' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label'        => 'Enable Minimum Data Set',
                    'description'  =>
                        'Enable this for gTLD registries that follow ICANN Minimum Data Set rules. ' .
                        'When enabled, contact data is managed at account level and cannot be edited per domain.',
                ]],

                'eurid_billing_contact' => ['text', [
                    'label'       => 'EURid Billing Contact ID',
                    'required'    => false,
                    'default'     => '',
                    'description' => 'Optional billing contact handle for EURid. Used only when EPP profile is EU.',
                ]],

                'pl_contact_prefix' => ['text', [
                    'label'       => 'NASK (.pl) Contact Prefix',
                    'required'    => false,
                    'default'     => '',
                    'description' => 'Optional contact ID prefix for NASK (.pl). Used when EPP profile is PL.',
                ]],

                'se_registry_lock' => ['select', [
                    'label' => 'IIS (.se/.nu) Registry Lock',
                    'default' => '',
                    'multiOptions' => [
                        '' => 'Not used (lock = clientTransfer/DeleteProhibited)',
                        'outofband' => 'Registry lock, unlocked out of band',
                        'password' => 'Registry lock, unlocked with password',
                    ],
                    'description' => 'SE only. Requires the IIS registry lock service. Lock activates registryLock-1.0; unlocking is done at IIS, not via EPP.',
                ]],

                'se_holder_change' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label' => 'IIS (.se/.nu) Allow Holder Change',
                    'default' => '0',
                    'description' => 'SE only. When the Company Number (orgno) differs from the registrant at IIS, create a new registrant contact and move the domain to it. Leave off if holder changes must be verified manually first.',
                ]],

                'se_delete_at_expiry' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label' => 'IIS (.se/.nu) Deactivate at Expiry',
                    'default' => '0',
                    'description' => 'SE only. Delete sets iis:clientDelete with atExpDate=true (deactivate at expiry) instead of deactivating immediately.',
                ]],

                'ro_person_type_field' => ['select', [
                    'label' => 'RoTLD Person Type Field',
                    'default' => 'custom_1',
                    'multiOptions' => $roTypeFields,
                    'description' => 'RO only. Client-profile field containing p, ap, nc, c, gi, pi or o. Empty values use p/c based on Company Name.',
                ]],

                'ro_fiscal_code_field' => ['select', [
                    'label' => 'RoTLD CNP / Fiscal Code Field',
                    'default' => 'custom_2',
                    'multiOptions' => $roDataFields,
                    'description' => 'RO only. Empty custom values fall back to Company VAT for companies or the contact document number for individuals.',
                ]],

                'ro_registration_number_field' => ['select', [
                    'label' => 'RoTLD Registration Number Field',
                    'default' => 'company_number',
                    'multiOptions' => $roDataFields,
                    'description' => 'RO only. Company registration number; required for Romanian commercial companies.',
                ]],

                'debug_log' => ['radio', [
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'label'        => 'EPP Debug Logging',
                    'default'      => '0',
                    'description'  =>
                        'Write EPP requests and responses to the Module Log for troubleshooting. ' .
                        'Enable only while debugging, then disable.',
                ]],

                'debug_log_path' => ['text', [
                    'label'       => 'EPP Debug Log Path',
                    'required'    => false,
                    'default'     => __DIR__ . '/../log',
                    'description' => 'Absolute directory for raw EPP request and response logs.',
                ]],

            ],
        ];
    }

    public function isDomaincanBeTransferred(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Checking if domain can be transferred: ' . $domain->getName());

        if (($this->config['registry_profile'] ?? 'generic') === 'RO') {
            // Foreign-domain info may be restricted; the transfer key is checked on request.
            if ($this->isDomainAvailable($domain)) {
                throw new Registrar_Exception('An unregistered domain cannot be transferred.');
            }
            return true;
        }

        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);

            if (!empty($info['error'])) {
                throw new Registrar_Exception((string)$info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo (transfer check) ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $statuses = $info['status'] ?? [];
            $statuses = is_array($statuses) ? $statuses : [$statuses];

            $blocked = [
                'clientTransferProhibited',
                'serverTransferProhibited',
            ];

            foreach ($statuses as $st) {

                if ($st === null || $st === '') {
                    continue;
                }

                if (is_array($st)) {
                    $st = $st['s'] ?? $st['status'] ?? $st['value'] ?? '';
                }

                if (in_array($st, $blocked, true)) {
                    throw new Registrar_Exception(
                        'Domain transfer is prohibited (status: ' . $st . '). ' .
                        'Please unlock the domain at the current registrar and try again.'
                    );
                }

                if ($st === 'pendingTransfer') {
                    throw new Registrar_Exception('Domain already has a pending transfer.');
                }
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain transfer check failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function isDomainAvailable(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Checking domain availability: ' . $domain->getName());
        
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $domainCheck = $epp->domainCheck([
                'domains' => [$domain_name],
            ]);

            if (!empty($domainCheck['error'])) {
                throw new Registrar_Exception((string)$domainCheck['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainCheck ' . $domain->getName() . ': ' .
                    json_encode($domainCheck, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $item = array_values($domainCheck['domains'] ?? [])[0] ?? null;

            if (!$item || empty($item['name'])) {
                throw new Registrar_Exception('Domain check failed: empty response');
            }

            if (!array_key_exists('avail', $item)) {
                throw new Registrar_Exception(
                    'Domain check failed: missing availability status'
                );
            }

            $avail = filter_var($item['avail'] ?? false, FILTER_VALIDATE_BOOL);

            if ($avail) {
                return true;
            }

            return false;
        } catch (Registrar_Exception  $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain availability check failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function modifyNs(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Modifying nameservers: ' . $domain->getName());
        $this->getLog()->debug('Ns1: ' . $domain->getNs1());
        $this->getLog()->debug('Ns2: ' . $domain->getNs2());
        $this->getLog()->debug('Ns3: ' . $domain->getNs3());
        $this->getLog()->debug('Ns4: ' . $domain->getNs4());
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);

            if (isset($info['error'])) {
                throw new Registrar_Exception($info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $current = [];
            foreach (($info['ns'] ?? []) as $ns) {
                $ns = (string)$ns;
                if ($ns !== '') {
                    $current[] = $ns;
                }
            }

            $add = [];
            foreach (['ns1','ns2','ns3','ns4'] as $k) {
                $v = $domain->{'get' . ucfirst($k)}();
                if (empty($v)) {
                    continue;
                }

                $v = (string)$v;
                $v = function_exists('idn_to_ascii')
                    ? (idn_to_ascii($v, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $v)
                    : $v;

                if (in_array($v, $current, true)) {
                    continue;
                }

                $add[$k] = $v;
            }

            $profile = $this->config['registry_profile'] ?? 'generic';
            if (($this->config['ns_mode'] ?? 'hostObj') !== 'hostAttr' && !in_array($profile, ['EU', 'HR', 'LV', 'GE'], true)) {
                if (!empty($add)) {
                    foreach ($add as $k => $nsName) {
                        $nsName = trim((string)$nsName);
                        if ($nsName === '') {
                            continue;
                        }

                        $hostCheck = $epp->hostCheck([
                            'hostname' => $nsName,
                        ]);

                        if (!empty($hostCheck['error'])) {
                            throw new Registrar_Exception((string)$hostCheck['error']);
                        }

                        if (!empty($this->config['debug_log'])) {
                            $this->getLog()->debug(
                                'EPP hostCheck ' . $domain->getName() . ': ' .
                                json_encode($hostCheck, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                            );
                        }

                        $items = array_values($hostCheck['hosts'] ?? []);
                        $item  = $items[0] ?? null;

                        if (!$item) {
                            continue;
                        }

                        $avail = filter_var($item['avail'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                        $avail = $avail ?? ((int)($item['avail'] ?? 0) === 1);

                        if (!$avail) {
                            continue;
                        }

                        // host:create
                        $hostCreate = $epp->hostCreate([
                            'hostname' => $nsName,
                        ]);

                        if (!empty($hostCreate['error'])) {
                            throw new Registrar_Exception((string)$hostCreate['error']);
                        }

                        if (!empty($this->config['debug_log'])) {
                            $this->getLog()->debug(
                                'EPP hostCreate ' . $domain->getName() . ': ' .
                                json_encode($hostCreate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                            );
                        }
                    }
                }
            }
            
            $final = [];
            foreach (range(1, 4) as $i) {
              $k = "getNs$i";
              $v = $domain->{$k}();
              if (!$v) {
                continue;
              }

              $v = (string)$v;
              $v = function_exists('idn_to_ascii')
                  ? (idn_to_ascii($v, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $v)
                  : $v;

              $final["ns$i"] = $v;
            }

            if (($this->config['ns_mode'] ?? 'hostObj') === 'hostAttr' || in_array($profile, ['EU', 'HR', 'LV', 'GE'], true)) {
                $payload = [
                    'domainname' => $domain_name,
                    'nss'        => [],
                ];

                foreach (array_values($final) as $host) {
                    $ns = ['hostName' => $host];

                    if (preg_match('/\.(eu|hr|ge|lv)$/i', $host)) {
                        $a = @dns_get_record($host, DNS_A);
                        if (!empty($a[0]['ip'])) {
                            $ns['ipv4'] = $a[0]['ip'];
                        }

                        $aaaa = @dns_get_record($host, DNS_AAAA);
                        if (!empty($aaaa[0]['ipv6'])) {
                            $ns['ipv6'] = $aaaa[0]['ipv6'];
                        }
                    }

                    $payload['nss'][] = $ns;
                }

                $domainUpdateNS = $epp->domainUpdateNS($payload);
            } else {
                $payload = ['domainname' => $domain_name];

                foreach (array_values($final) as $idx => $host) {
                    $payload['ns' . ($idx + 1)] = $host;
                }

                $domainUpdateNS = $epp->domainUpdateNS($payload);
            }

            if (!empty($domainUpdateNS['error'])) {
                throw new Registrar_Exception((string)$domainUpdateNS['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainUpdateNS ' . $domain->getName() . ': ' .
                    json_encode($domainUpdateNS, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Nameserver modification failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function transferDomain(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Transfering domain: ' . $domain->getName());
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $profile = $this->config['registry_profile'] ?? 'generic';
            if ($profile === 'RO') {
                if (trim((string)$domain->getEpp()) === '') {
                    throw new Registrar_Exception('The holder must supply a RoTLD registrar-transfer key.');
                }
                $domainTransfer = $epp->domainTransfer([
                    'domainname' => $domain_name,
                    'authInfoPw' => $domain->getEpp(),
                    'op' => 'request',
                ]);
            } else if ($profile === 'FR') {
                $domainInfo = $epp->domainInfo([
                    'domainname' => $domain_name,
                ]);

                if (isset($domainInfo['error'])) {
                    throw new Registrar_Exception($domainInfo['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainInfo ' . $domain->getName() . ': ' .
                        json_encode($domainInfo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                $adminId = null;
                $techId  = null;

                foreach (($domainInfo['contact'] ?? []) as $c) {
                    if (($c['type'] ?? '') === 'admin') {
                        $adminId = $c['id'] ?? null;
                    } elseif (($c['type'] ?? '') === 'tech') {
                        $techId = $c['id'] ?? null;
                    }
                }

                $domainTransfer = $epp->domainTransfer([
                    'domainname' => $domain_name,
                    'years'      => 1,
                    'authInfoPw' => $domain->getEpp(),
                    'op'         => 'request',
                    'admin'      => $adminId,
                    'tech'       => $techId,
                ]);
            } else {
                $domainTransfer = $epp->domainTransfer([
                    'domainname' => $domain_name,
                    'years'      => 1,
                    'authInfoPw' => $domain->getEpp(),
                    'op'         => 'request',
                ]);
            }

            if (isset($domainTransfer['error'])) {
                throw new Registrar_Exception($domainTransfer['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainTransfer ' . $domain->getName() . ': ' .
                    json_encode($domainTransfer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            if ($profile === 'RO') {
                if ((int)($domainTransfer['code'] ?? 0) !== 1000) {
                    throw new Registrar_Exception('RoTLD did not confirm an immediate transfer.');
                }
                $info = $epp->domainInfo(['domainname' => $domain_name]);
                if (!empty($info['error'])) {
                    throw new Registrar_Exception((string)$info['error']);
                }
                if (empty($this->config['clid']) || (string)($info['clID'] ?? '') !== (string)$this->config['clid']) {
                    throw new Registrar_Exception('RoTLD transfer sponsorship could not be confirmed.');
                }
                $expires = !empty($info['exDate']) ? strtotime((string)$info['exDate']) : false;
                if ($expires !== false) {
                    $domain->setExpirationTime($expires);
                }
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain transfer failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function getDomainDetails(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Getting domain details: ' . $domain->getName());
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);

            if (!empty($info['error'])) {
                throw new Registrar_Exception((string)$info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $crDate = (string)$info['crDate'];
            $exDate = (string)$info['exDate'];
            $eppcode = (string)$info['authInfo'];

            // Zero-based so $ns[0] maps to ns1 below (was 1-based, which shifted every nameserver by one).
            $ns = [];
            foreach (($info['ns'] ?? []) as $nsa) {
                if ($nsa === null || $nsa === '') {
                    continue;
                }
                $ns[] = (string) $nsa;
            }

            $crDate = strtotime($crDate);
            $exDate = strtotime($exDate);

            $domain->setRegistrationTime($crDate);
            $domain->setExpirationTime($exDate);
            if (($this->config['registry_profile'] ?? 'generic') !== 'RO') {
                $domain->setEpp($eppcode);
            }

            $domain->setNs1(isset($ns[0]) ? $ns[0] : '');
            $domain->setNs2(isset($ns[1]) ? $ns[1] : '');
            $domain->setNs3(isset($ns[2]) ? $ns[2] : '');
            $domain->setNs4(isset($ns[3]) ? $ns[3] : '');

            $statuses = $info['status'] ?? [];
            $statuses = is_array($statuses) ? $statuses : [$statuses];

            $domain->setLocked(
                array_reduce(
                    $statuses,
                    fn($carry, $s) => $carry || str_ends_with((string)$s, 'Prohibited'),
                    false
                ) || !empty($info['rl']['locked'])
            );

            $domain->setPrivacyEnabled(
                array_reduce(
                    $statuses,
                    fn($carry, $s) => $carry || str_contains((string)$s, 'hidden'),
                    false
                )
            );

            // FOSSBilling calls getDomainDetails after a renewal and during manual sync.
            global $di;
            if ((int)($info['code'] ?? 0) === 1000 && !empty($info['upDate'])
                && !empty($this->_order->service_id) && isset($di['mod_service'])) {
                try {
                    if ($di['mod_service']('extension')->isExtensionActive('mod', 'registrar')) {
                        $service = $di['mod_service']('registrar');
                        if (method_exists($service, 'recordRegistryUpdate')) {
                            $service->recordRegistryUpdate((int)$this->_order->service_id, $info['upDate']);
                        }
                    }
                } catch (\Throwable $e) {
                    error_log("Could not save registry update date for {$domain_name}. Check the Registrar module upgrade.");
                }
            }

            return $domain;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain information failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function deleteDomain(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Removing domain: ' . $domain->getName());
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            if (($this->config['registry_profile'] ?? 'generic') === 'SE') {
                // IIS: the registrar deactivates with iis:clientDelete (domain:update);
                // the registry then deactivates and later deregisters the domain.
                $domainDelete = $epp->domainClientDelete(
                    $domain_name,
                    true,
                    !empty($this->config['se_delete_at_expiry'])
                );
            } else {
                $domainDelete = $epp->domainDelete([
                    'domainname' => $domain_name,
                ]);
            }

            if (isset($domainDelete['error'])) {
                throw new Registrar_Exception($domainDelete['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainDelete ' . $domain->getName() . ': ' .
                    json_encode($domainDelete, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain deletion failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function registerDomain(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Registering domain: ' . $domain->getName(). ' for '.$domain->getRegistrationPeriod(). ' years');
        $client = $domain->getContactRegistrar();
        if (($this->config['registry_profile'] ?? 'generic') === 'PT' && !empty($this->config['min_data_set'])) {
            throw new Registrar_Exception('PT registrations require the full contact data set.');
        }

        $roFields = ($this->config['registry_profile'] ?? 'generic') === 'RO'
            ? $this->getRoContactFields($client)
            : [];

        $seFields = ($this->config['registry_profile'] ?? 'generic') === 'SE'
            ? $this->getSeContactFields($client)
            : [];

        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $domainCheck = $epp->domainCheck([
                'domains' => [$domain_name],
            ]);

            if (!empty($domainCheck['error'])) {
                throw new Registrar_Exception((string)$domainCheck['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainCheck ' . $domain->getName() . ': ' .
                    json_encode($domainCheck, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $item = array_values($domainCheck['domains'] ?? [])[0] ?? null;

            if (!$item || empty($item['name'])) {
                throw new Registrar_Exception('Domain check failed: empty response');
            }

            $avail = filter_var($item['avail'] ?? false, FILTER_VALIDATE_BOOL);
            $reason = (string)($item['reason'] ?? '');

            if (!$avail) {
                throw new Registrar_Exception(
                    'Domain is not available' . ($reason ? ': ' . $reason : '')
                );
            }
            
            if (empty($this->config['min_data_set'])) {
                $contacts = [];

                $contactTypeMap = [
                    'EU'      => ['registrant', 'tech'],                 // EURid
                    'SWITCH'=> ['registrant', 'tech'],
                    'PL'=> ['registrant'],
                    'GE'=> ['registrant'],
                    'RO'=> ['registrant'],
                    // IIS: SeEpp::domainCreate sends only the registrant, so don't create unused contacts.
                    'SE'=> ['registrant'],
                    'generic'=> ['registrant', 'admin', 'tech', 'billing'],
                    'VRSN'   => ['registrant', 'admin', 'tech', 'billing'],
                ];

                $profile = $this->config['registry_profile'] ?? 'generic';
                
                $contactTypes = $contactTypeMap[$profile]
                    ?? $contactTypeMap['generic'];

                $registrarPrefix = strtoupper(trim((string)($this->config['registrarprefix'] ?? '')));
                $contactPostalType = ($this->config['contact_postal_type'] ?? 'int') === 'loc' ? 'loc' : 'int';

                foreach ($contactTypes as $i => $contactType) {

                    $id = strtoupper($this->epp_random_contact_id()) . ($registrarPrefix !== '' ? '-' . $registrarPrefix : '');
                    if ($profile === 'SE') {
                        $id = $this->seContactId();
                    }
                    if ($profile === 'PL') {
                        $prefix = trim($this->config['pl_contact_prefix'] ?? '');

                        if ($prefix !== '') {
                            $id = $prefix . $id;
                        }
                    }
                    $authInfoPw = $this->epp_random_auth_pw();

                    $contactParams = [
                        'id'              => $id,
                        'type'            => $contactPostalType,
                        'firstname'       => $client->getFirstName() ?? '',
                        'lastname'        => $client->getLastName() ?? '',
                        'companyname'     => $client->getCompany() ?? '',
                        'address1'        => $client->getAddress1() ?? '',
                        'address2'        => $client->getAddress2() ?? '',
                        'city'            => $client->getCity() ?? '',
                        'state'           => $client->getState() ?? '',
                        'postcode'        => $client->getZip() ?? '',
                        'country'         => $client->getCountry() ?? '',
                        'fullphonenumber' => 
                            ($cc = preg_replace('/\D+/', '', (string) $client->getTelCc())) &&
                            ($tel = preg_replace('/\D+/', '', (string) $client->getTel()))
                                ? '+' . $cc . '.' . $tel
                                : '',
                        'email'           => $client->getEmail() ?? '',
                        'authInfoPw'      => $authInfoPw,
                        // RoTLD holder fields
                        'person_type' => $roFields['person_type'] ?? null,
                        'cnp_fiscal_code' => $roFields['cnp_fiscal_code'] ?? null,
                        'registration_number' => $roFields['registration_number'] ?? null,
                        // EU-only extras
                        'euType'    => ($profile === 'EU') ? $contactType : null,
                        // SE-only extras
                        'orgno'  => ($profile === 'SE') ? ($seFields['orgno'] ?? '') : null,
                        'vatno' => ($profile === 'SE') ? ($seFields['vatno'] ?? '') : null,
                        // LV-only extras
                        'regNr' => ($profile === 'LV')
                            ? ($client->getCompanyNumber() ? $client->getCompanyNumber() : ($client->getDocumentNr() ?? null))
                            : null,
                        'vatNr' => ($profile === 'LV' && $client->getCompanyNumber())
                            ? strtoupper($client->getCountry()) . $client->getCompanyNumber()
                            : null,
                        // HR-only extras
                        'nin' => ($profile === 'HR')
                            ? ($client->getCompanyNumber() ? $client->getCompanyNumber() : ($client->getDocumentNr() ?? null))
                            : null,
                        'nin_type' => ($profile === 'SI')
                            ? (trim((string)($client->getCompany() ?? '')) !== '' ? 'org' : 'person')
                            : (($profile === 'HR')
                                ? ($client->getCompanyNumber() ? 'company' : 'personal')
                                : null),
                        // PT-only extras
                        'vat' => ($profile === 'PT' && $client->getCompanyNumber())
                            ? strtoupper($client->getCountry()) . $client->getCompanyNumber()
                            : null,
                        'validated' => null,
                        'validatedDate' => null,
                        // GE-only extras
                        'nin' => ($profile === 'GE')
                            ? ($client->getCompanyNumber() ? $client->getCompanyNumber() : ($client->getDocumentNr() ?? null))
                            : null,
                    ];
                    if ($profile === 'PT') {
                        $contactParams = array_replace($contactParams, $this->getPtValidation($contactParams));
                    }
                    $contactCreate = $epp->contactCreate($contactParams);

                    if (!empty($contactCreate['error'])) {
                        throw new Registrar_Exception((string)$contactCreate['error']);
                    }
                    
                    if (!empty($this->config['debug_log'])) {
                        $this->getLog()->debug(
                            'EPP contactCreate ' . $domain->getName() . ': ' .
                            json_encode($contactCreate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }

                    if ($profile === 'RO' && empty($contactCreate['id'])) {
                        throw new Registrar_Exception('RoTLD did not return its assigned contact ID.');
                    }
                    $createdId = $contactCreate['id'] ?? $id;
                    $contacts[$i + 1] = $createdId;
                }
            }

            $profile = $this->config['registry_profile'] ?? 'generic';
            if (($this->config['ns_mode'] ?? 'hostObj') !== 'hostAttr' && !in_array($profile, ['EU', 'HR', 'LV', 'GE'], true)) {
                foreach (['ns1','ns2','ns3','ns4'] as $nsKey) {
                    $hostname = $domain->{'get' . ucfirst($nsKey)}();
                    if (empty($hostname)) {
                        continue;
                    }

                    $hostname = (string)$hostname;
                    $hostname = function_exists('idn_to_ascii')
                        ? (idn_to_ascii($hostname, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $hostname)
                        : $hostname;

                    $hostCheck = $epp->hostCheck([
                        'hostname' => $hostname,
                    ]);

                    if (!empty($hostCheck['error'])) {
                        throw new Registrar_Exception((string)$hostCheck['error']);
                    }

                    if (!empty($this->config['debug_log'])) {
                        $this->getLog()->debug(
                            'EPP hostCheck ' . $domain->getName() . ': ' .
                            json_encode($hostCheck, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }

                    $items = array_values($hostCheck['hosts'] ?? []);
                    $item  = $items[0] ?? null;

                    if (!$item) {
                        continue;
                    }

                    $avail = filter_var($item['avail'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                    $avail = $avail ?? ((int)($item['avail'] ?? 0) === 1);

                    if (!$avail) {
                        continue;
                    }

                    $hostCreate = $epp->hostCreate([
                        'hostname' => $hostname,
                    ]);

                    if (!empty($hostCreate['error'])) {
                        throw new Registrar_Exception((string)$hostCreate['error']);
                    }

                    if (!empty($this->config['debug_log'])) {
                        $this->getLog()->debug(
                            'EPP hostCreate ' . $domain->getName() . ': ' .
                            json_encode($hostCreate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }
                }
            }

            $period     = (int)($domain->getRegistrationPeriod() ?? 1);
            
            $nss = [];
            if (($this->config['ns_mode'] ?? 'hostObj') === 'hostAttr' || in_array($profile, ['EU', 'HR', 'LV', 'GE'], true)) {
                foreach (['ns1','ns2','ns3','ns4'] as $nsKey) {
                    $host = $domain->{'get' . ucfirst($nsKey)}();
                    if (empty($host)) {
                        continue;
                    }

                    $host = (string)$host;
                    $host = function_exists('idn_to_ascii')
                        ? (idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host)
                        : $host;

                    $ns = ['hostName' => $host];

                    if (preg_match('/\.(eu|hr|ge|lv)$/i', $host)) {
                        $a = @dns_get_record($host, DNS_A);
                        if (!empty($a[0]['ip'])) {
                            $ns['ipv4'] = $a[0]['ip'];
                        }

                        $aaaa = @dns_get_record($host, DNS_AAAA);
                        if (!empty($aaaa[0]['ipv6'])) {
                            $ns['ipv6'] = $aaaa[0]['ipv6'];
                        }
                    }

                    $nss[] = $ns;
                }
            } else {
                foreach (['ns1','ns2','ns3','ns4'] as $nsKey) {
                    $hostname = $domain->{'get' . ucfirst($nsKey)}();
                    if (!empty($hostname)) {
                        $hostname = (string)$hostname;
                        $hostname = function_exists('idn_to_ascii')
                            ? (idn_to_ascii($hostname, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $hostname)
                            : $hostname;

                        $nss[] = $hostname;
                    }
                }
            }

            $authInfoPw = $this->epp_random_auth_pw();

            $payload = [
                'domainname' => $domain_name,
                'period'     => $period,
                'nss'        => $nss,
                'authInfoPw' => $authInfoPw,
            ];

            if (empty($this->config['min_data_set'])) {
                $payload['registrant'] = $contacts[1] ?? null;

                $mapIndex = [
                    'admin'   => 2,
                    'tech'    => 3,
                    'billing' => 4,
                ];

                if (in_array('tech', $contactTypes, true) && !in_array('admin', $contactTypes, true) && !in_array('billing', $contactTypes, true)) {
                    $mapIndex['tech'] = 2;
                }

                $contactsPayload = [];

                foreach (['admin','tech','billing'] as $role) {
                    if (!in_array($role, $contactTypes, true)) {
                        continue;
                    }

                    $idx = $mapIndex[$role] ?? null;
                    if ($idx && !empty($contacts[$idx])) {
                        $contactsPayload[$role] = $contacts[$idx];
                    }
                }

                if ($profile === 'EU') {
                    $euridBilling = trim($this->config['eurid_billing_contact'] ?? '');
                    if ($euridBilling !== '') {
                        $contactsPayload['billing'] = $euridBilling;
                    }
                }

                if (!empty($contactsPayload)) {
                    $payload['contacts'] = $contactsPayload;
                }
            }

            $domainCreate = $epp->domainCreate($payload);

            if (!empty($domainCreate['error'])) {
                throw new Registrar_Exception((string)$domainCreate['error']);
            }

            if ($profile === 'GE' && trim((string)($client->getCompany() ?? '')) === '') {
                $clTRID = str_replace('.', '', round(microtime(1), 3));

                $xml = array(
                    'xml' => '<?xml version="1.0" encoding="UTF-8"?>
                        <epp xmlns="urn:ietf:params:xml:ns:epp-1.0" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
                           <command>
                              <update>
                                 <domain:update xmlns:domain="urn:ietf:params:xml:ns:domain-1.0" xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
                                    <domain:name>'.$domain_name.'</domain:name>
                                    <domain:add>
                                       <domain:status s="hiddenInWhoIs" lang="en" />
                                    </domain:add>
                                 </domain:update>
                              </update>
                            <clTRID>'.$clTRID.'</clTRID>
                          </command>
                        </epp>');
                $rawXml = $epp->rawXml($xml);

                if (isset($rawXml['error'])) {
                    throw new Registrar_Exception('GE privacy update failed: ' . $rawXml['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP rawXml ' . $domain->getName() . ': ' .
                        json_encode($rawXml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainCreate ' . $domain->getName() . ': ' .
                    json_encode($domainCreate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain registration failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function renewDomain(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Renewing domain: ' . $domain->getName());
        $profile = $this->config['registry_profile'] ?? 'generic';
        if ($profile === 'LV') {
            throw new Registrar_Exception("Not supported.");
        }
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $domainRenew = $epp->domainRenew([
                'domainname' => $domain_name,
                'regperiod'  => 1,
            ]);

            if (isset($domainRenew['error'])) {
                throw new Registrar_Exception($domainRenew['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainRenew ' . $domain->getName() . ': ' .
                    json_encode($domainRenew, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            if ((int)($domainRenew['code'] ?? 0) === 1000) {
                $exDate = strtotime($domainRenew['exDate']);
                $domain->setExpirationTime($exDate);

                return true;
            } else {
                return false;
            }
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain renewal failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function modifyContact(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Updating contact info: ' . $domain->getName());

        if ($this->config['min_data_set'] === true) {
            throw new Registrar_Exception("To change contact information, please update your account profile.");
        }

        if (($this->config['registry_profile'] ?? 'generic') === 'SE') {
            return $this->modifyContactSe($domain);
        }

        $client = $domain->getContactRegistrar();
        $profile = $this->config['registry_profile'] ?? 'generic';
        $contactPostalType = ($this->config['contact_postal_type'] ?? 'int') === 'loc' ? 'loc' : 'int';
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);

            if (isset($info['error'])) {
                throw new Registrar_Exception($info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $dcontact = [];

            if (!empty($info['registrant'])) {
                $dcontact['registrant'] = (string)$info['registrant'];
            }

            $contacts = $info['contact'] ?? [];
            if (!is_array($contacts)) {
                $contacts = [];
            }

            foreach ($contacts as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $type = (string)($row['type'] ?? '');
                $cid  = (string)($row['id'] ?? '');

                if ($type === '' || $cid === '') {
                    continue;
                }

                if (in_array($type, ['admin','tech','billing'], true)) {
                    $dcontact[$type] = $cid;
                }
            }

            foreach($dcontact as $type => $id) {
                $a = array();
                if ($type == 'registrant') {
                    $a = $domain->getContactRegistrar();
                }
                elseif ($type == 'admin') {
                    $a = $domain->getContactAdmin();
                }
                elseif ($type == 'tech') {
                    $a = $domain->getContactTech();
                }
                elseif ($type == 'billing') {
                    $a = $domain->getContactBilling();
                }

                if (empty($a)) {
                    continue;
                }

                $contactParams = [
                    'id'               => $id,
                    'type'             => $contactPostalType,
                    'firstname'        => $client->getFirstName(),
                    'lastname'         => $client->getLastName(),
                    'companyname'      => $client->getCompany(),
                    'address1'         => $client->getAddress1(),
                    'address2'         => $client->getAddress2(),
                    'city'             => $client->getCity(),
                    'state'            => $client->getState(),
                    'postcode'         => $client->getZip(),
                    'country'          => $client->getCountry(),
                    'fullphonenumber' => 
                        ($cc = preg_replace('/\D+/', '', (string) $client->getTelCc())) &&
                        ($tel = preg_replace('/\D+/', '', (string) $client->getTel()))
                            ? '+' . $cc . '.' . $tel
                            : '',
                    'email'            => $client->getEmail(),
                    'validated' => null,
                    'validatedDate' => null,
                ];
                if ($profile === 'PT') {
                    // PT contact:update does not change VAT; bind the approval to the existing registry value.
                    $registryContact = $epp->contactInfo(['contact' => $id]);
                    if (!empty($registryContact['error']) || !isset($registryContact['vat'])) {
                        throw new Registrar_Exception('Cannot verify the existing PT contact VAT.');
                    }
                    $contactParams['vat'] = $registryContact['vat'];
                    $contactParams = array_replace($contactParams, $this->getPtValidation($contactParams));
                }
                $contactUpdate = $epp->contactUpdate($contactParams);

                if (isset($contactUpdate['error'])) {
                    throw new Registrar_Exception((string)$contactUpdate['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP contactUpdate ' . $domain->getName() . ': ' .
                        json_encode($contactUpdate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
            }
            
            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Contact update failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function enablePrivacyProtection(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Enabling Privacy protection: ' . $domain->getName());

        if ($this->config['min_data_set'] === true) {
            throw new Registrar_Exception("Privacy protection is controlled by the registry and cannot be changed.");
        }

        $profile = $this->config['registry_profile'] ?? 'generic';
        $contactPostalType = ($this->config['contact_postal_type'] ?? 'int') === 'loc'
            ? 'loc'
            : 'int';

        if ($profile === 'GE') {
            try {
                $epp = $this->epp_client();
                $domain_name = $domain->getName();
                $domain_name = function_exists('idn_to_ascii')
                    ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                    : $domain_name;
                $clTRID = str_replace('.', '', round(microtime(1), 3));

                $xml = array(
                    'xml' => '<?xml version="1.0" encoding="UTF-8"?>
                        <epp xmlns="urn:ietf:params:xml:ns:epp-1.0" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
                           <command>
                              <update>
                                 <domain:update xmlns:domain="urn:ietf:params:xml:ns:domain-1.0" xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
                                    <domain:name>'.$domain_name.'</domain:name>
                                    <domain:add>
                                       <domain:status s="hiddenInWhoIs" lang="en" />
                                    </domain:add>
                                 </domain:update>
                              </update>
                            <clTRID>'.$clTRID.'</clTRID>
                          </command>
                        </epp>');
                $rawXml = $epp->rawXml($xml);

                if (isset($rawXml['error'])) {
                    throw new Registrar_Exception($rawXml['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP rawXml ' . $domain->getName() . ': ' .
                        json_encode($rawXml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                return true;
            } catch (Registrar_Exception $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new Registrar_Exception(
                    'Privacy protection enable failed. Please try again later.'
                );
            } finally {
                if (isset($epp)) {
                    $this->epp_client_logout($epp);
                }
            }
        } else {
            try {
                $epp = $this->epp_client();
                $domain_name = $domain->getName();
                $domain_name = function_exists('idn_to_ascii')
                    ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                    : $domain_name;

                $info = $epp->domainInfo([
                    'domainname' => $domain_name,
                ]);

                if (isset($info['error'])) {
                    throw new Registrar_Exception($info['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainInfo ' . $domain->getName() . ': ' .
                        json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                $dcontact = [];
                if (!empty($info['registrant'])) {
                    $dcontact['registrant'] = (string)$info['registrant'];
                }

                $rows = $info['contact'] ?? [];
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (!is_array($row)) continue;

                        $type = (string)($row['type'] ?? '');
                        $id   = (string)($row['id'] ?? '');

                        if ($type === '' || $id === '') continue;

                        $dcontact[$type] = $id;
                    }
                }

                $contact = [];
                foreach ($dcontact as $id) {
                    if (isset($contact[$id])) {
                        continue;
                    }
                    
                    $clTRID = str_replace('.', '', round(microtime(1), 3));

                    $xml = array(
                        'xml' => '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
                <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
                     xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                     xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
                  <command>
                    <update>
                      <contact:update xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
                        <contact:id>'.$id.'</contact:id>
                        <contact:chg>
                          <contact:disclose flag="0">
                            <contact:name type="'.$contactPostalType.'"/>
                            <contact:addr type="'.$contactPostalType.'"/>
                            <contact:voice/>
                            <contact:fax/>
                            <contact:email/>
                          </contact:disclose>
                        </contact:chg>
                      </contact:update>
                    </update>
                    <clTRID>'.$clTRID.'</clTRID>
                  </command>
                </epp>
                ');
                    $rawXml = $epp->rawXml($xml);
                    
                    if (isset($rawXml['error'])) {
                        throw new Registrar_Exception($rawXml['error']);
                    }

                    if (!empty($this->config['debug_log'])) {
                        $this->getLog()->debug(
                            'EPP rawXml ' . $domain->getName() . ': ' .
                            json_encode($rawXml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }
                }

                return true;
            } catch (Registrar_Exception $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new Registrar_Exception(
                    'Privacy protection enable failed. Please try again later.'
                );
            } finally {
                if (isset($epp)) {
                    $this->epp_client_logout($epp);
                }
            }
        }
    }

    public function disablePrivacyProtection(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Disabling Privacy protection: ' . $domain->getName());

        if ($this->config['min_data_set'] === true) {
            throw new Registrar_Exception("Privacy protection is controlled by the registry and cannot be changed.");
        }

        $profile = $this->config['registry_profile'] ?? 'generic';
        $contactPostalType = ($this->config['contact_postal_type'] ?? 'int') === 'loc'
            ? 'loc'
            : 'int';

        if ($profile === 'GE') {
            try {
                $epp = $this->epp_client();
                $domain_name = $domain->getName();
                $domain_name = function_exists('idn_to_ascii')
                    ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                    : $domain_name;
                $clTRID = str_replace('.', '', round(microtime(1), 3));

                $xml = array(
                    'xml' => '<?xml version="1.0" encoding="UTF-8"?>
                        <epp xmlns="urn:ietf:params:xml:ns:epp-1.0" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
                           <command>
                              <update>
                                 <domain:update xmlns:domain="urn:ietf:params:xml:ns:domain-1.0" xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
                                    <domain:name>'.$domain_name.'</domain:name>
                                    <domain:rem>
                                       <domain:status s="hiddenInWhoIs" lang="en" />
                                    </domain:rem>
                                 </domain:update>
                              </update>
                            <clTRID>'.$clTRID.'</clTRID>
                          </command>
                        </epp>');
                $rawXml = $epp->rawXml($xml);

                if (isset($rawXml['error'])) {
                    throw new Registrar_Exception($rawXml['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP rawXml ' . $domain->getName() . ': ' .
                        json_encode($rawXml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                return true;
            } catch (Registrar_Exception $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new Registrar_Exception(
                    'Privacy protection disable failed. Please try again later.'
                );
            } finally {
                if (isset($epp)) {
                    $this->epp_client_logout($epp);
                }
            }
        } else {
            try {
                $epp = $this->epp_client();
                $domain_name = $domain->getName();
                $domain_name = function_exists('idn_to_ascii')
                    ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                    : $domain_name;

                $info = $epp->domainInfo([
                    'domainname' => $domain_name,
                ]);

                if (isset($info['error'])) {
                    throw new Registrar_Exception($info['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainInfo ' . $domain->getName() . ': ' .
                        json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                $dcontact = [];
                if (!empty($info['registrant'])) {
                    $dcontact['registrant'] = (string)$info['registrant'];
                }

                $rows = $info['contact'] ?? [];
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (!is_array($row)) continue;

                        $type = (string)($row['type'] ?? '');
                        $id   = (string)($row['id'] ?? '');

                        if ($type === '' || $id === '') continue;

                        $dcontact[$type] = $id;
                    }
                }

                $contact = [];
                foreach ($dcontact as $id) {
                    if (isset($contact[$id])) {
                        continue;
                    }
                    
                    $clTRID = str_replace('.', '', round(microtime(1), 3));

                    $xml = array(
                        'xml' => '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
                <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
                     xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                     xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
                  <command>
                    <update>
                      <contact:update xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
                        <contact:id>'.$id.'</contact:id>
                        <contact:chg>
                          <contact:disclose flag="1">
                            <contact:name type="'.$contactPostalType.'"/>
                            <contact:addr type="'.$contactPostalType.'"/>
                            <contact:voice/>
                            <contact:fax/>
                            <contact:email/>
                          </contact:disclose>
                        </contact:chg>
                      </contact:update>
                    </update>
                    <clTRID>'.$clTRID.'</clTRID>
                  </command>
                </epp>
                ');
                    $rawXml = $epp->rawXml($xml);
                    
                    if (isset($rawXml['error'])) {
                        throw new Registrar_Exception($rawXml['error']);
                    }

                    if (!empty($this->config['debug_log'])) {
                        $this->getLog()->debug(
                            'EPP rawXml ' . $domain->getName() . ': ' .
                            json_encode($rawXml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                        );
                    }
                }

                return true;
            } catch (Registrar_Exception $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new Registrar_Exception(
                    'Privacy protection disable failed. Please try again later.'
                );
            } finally {
                if (isset($epp)) {
                    $this->epp_client_logout($epp);
                }
            }
        }
    }

    public function getEpp(Registrar_Domain $domain)
    {
        if (($this->config['registry_profile'] ?? 'generic') === 'RO') {
            throw new Registrar_Exception('The domain holder must generate the registrar-transfer key at https://www.rotld.ro/domadmin. The domain management password is not a transfer key.');
        }

        $this->getLog()->debug('Retrieving domain transfer code: ' . $domain->getName());
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;
            $eppcode = null;
            
            if (!empty($this->config['set_authinfo_on_info'])) {
                $eppcode = $this->epp_random_auth_pw();

                $info = $epp->domainUpdateAuthinfo([
                    'domainname' => $domain_name,
                    'authInfo'   => $eppcode,
                ]);
                
                if (isset($info['error'])) {
                    throw new Registrar_Exception($info['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainUpdateAuthinfo ' . $domain->getName() . ': ' .
                        json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
            } else {
                $info = $epp->domainInfo([
                    'domainname' => $domain_name,
                ]);

                if (!empty($info['error'])) {
                    throw new Registrar_Exception((string)$info['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainInfo ' . $domain->getName() . ': ' .
                        json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }

                $eppcode = (string)$info['authInfo'];
            }

            return $eppcode;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain authcode generation failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function lock(Registrar_Domain $domain)
    {
        $this->getLog()->debug('Locking domain: ' . $domain->getName());
        $return = array();
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            if (($this->config['registry_profile'] ?? 'generic') === 'SE'
                && ($this->config['se_registry_lock'] ?? '') !== '') {
                $resp = $epp->domainRegistryLock($domain_name, $this->config['se_registry_lock']);
                if (!empty($resp['error'])) {
                    throw new Registrar_Exception((string)$resp['error']);
                }
                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainRegistryLock ' . $domain->getName() . ': ' .
                        json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
                return $return;
            }

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);
                
            if (isset($info['error'])) {
                throw new Registrar_Exception($info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $statuses = $info['status'] ?? [];
            if (!is_array($statuses)) {
                $statuses = [$statuses];
            }

            $status = [];
            foreach ($statuses as $st) {
                $st = (string)$st;
                if ($st === '') {
                    continue;
                }

                if (!preg_match('/^client.+Prohibited$/i', $st)) {
                    continue;
                }

                $status[$st] = true;
            }

            $add = [];

            $profile = $this->config['registry_profile'] ?? 'generic';

            $statuses = ['clientDeleteProhibited', 'clientTransferProhibited'];

            if ($profile === 'GE') {
                $statuses = ['clientTransferProhibited', 'clientUpdateProhibited'];
            }

            foreach ($statuses as $st) {
                if (!isset($status[$st])) {
                    $add[] = $st;
                }
            }

            foreach ($add as $st) {
                $resp = $epp->domainUpdateStatus([
                    'domainname' => $domain_name,
                    'command'    => 'add',
                    'status'     => $st,
                ]);

                if (!empty($resp['error'])) {
                    throw new Registrar_Exception((string)$resp['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainUpdateStatus ' . $domain->getName() . ': ' .
                        json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
            }

            return $return;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain lock failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function unlock(Registrar_Domain $domain)
    {
        if (($this->config['registry_profile'] ?? 'generic') === 'SE'
            && ($this->config['se_registry_lock'] ?? '') !== '') {
            throw new Registrar_Exception(
                'IIS registry lock cannot be released via EPP. Unlock it at IIS '
                . (($this->config['se_registry_lock'] ?? '') === 'password' ? 'with the unlock password.' : 'out of band.')
            );
        }

        $this->getLog()->debug('Unlocking: ' . $domain->getName());
        $return = array();
        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo([
                'domainname' => $domain_name,
            ]);
                
            if (isset($info['error'])) {
                throw new Registrar_Exception($info['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainInfo ' . $domain->getName() . ': ' .
                    json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $statuses = $info['status'] ?? [];
            if (!is_array($statuses)) {
                $statuses = [$statuses];
            }

            $status = [];
            foreach ($statuses as $st) {
                $st = (string)$st;
                if ($st === '') {
                    continue;
                }

                if (!preg_match('/^client.+Prohibited$/i', $st)) {
                    continue;
                }

                $status[$st] = true;
            }

            $rem = [];

            $profile = $this->config['registry_profile'] ?? 'generic';

            $statuses = ['clientDeleteProhibited', 'clientTransferProhibited'];

            if ($profile === 'GE') {
                $statuses = ['clientTransferProhibited', 'clientUpdateProhibited'];
            }

            foreach ($statuses as $st) {
                if (isset($status[$st])) {
                    $rem[] = $st;
                }
            }

            foreach ($rem as $st) {
                $resp = $epp->domainUpdateStatus([
                    'domainname' => $domain_name,
                    'command'    => 'rem',
                    'status'     => $st,
                ]);

                if (!empty($resp['error'])) {
                    throw new Registrar_Exception((string)$resp['error']);
                }

                if (!empty($this->config['debug_log'])) {
                    $this->getLog()->debug(
                        'EPP domainUpdateStatus ' . $domain->getName() . ': ' .
                        json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    );
                }
            }

            return $return;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'Domain unlock failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    /**
     * DomainX host-object capability check. Nameservers managed as domain
     * hostAttr values have no independent EPP host object to edit.
     */
    public function supportsGlue(Registrar_Domain $domain): bool
    {
        if (($this->config['ns_mode'] ?? 'hostObj') !== 'hostObj') {
            return false;
        }

        $profile = trim((string) ($this->config['registry_profile'] ?? 'generic'));

        if (in_array($profile, ['EE', 'EU', 'FI', 'GE', 'GR', 'HR', 'IS', 'IT', 'LT', 'LV'], true)) {
            return false;
        }

        if ($profile === 'generic') {
            return in_array(
                'urn:ietf:params:xml:ns:host-1.0',
                $this->config['login_objects'] ?? [],
                true
            );
        }

        return true;
    }

    /** @param array<string, mixed> $params */
    public function getGlueHost(Registrar_Domain $domain, array $params): array
    {
        return $this->glueCommand($domain, 'info', $params);
    }

    /** @param array<string, mixed> $params */
    public function createGlueHost(Registrar_Domain $domain, array $params): array
    {
        return $this->glueCommand($domain, 'create', $params);
    }

    /** @param array<string, mixed> $params */
    public function updateGlueHost(Registrar_Domain $domain, array $params): array
    {
        return $this->glueCommand($domain, 'update', $params);
    }

    /** @param array<string, mixed> $params */
    public function deleteGlueHost(Registrar_Domain $domain, array $params): array
    {
        return $this->glueCommand($domain, 'delete', $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function glueCommand(Registrar_Domain $domain, string $command, array $params): array
    {
        if (!$this->supportsGlue($domain)) {
            throw new Registrar_Exception('Glue host objects are not supported for this TLD.');
        }

        $methods = [
            'info' => 'hostInfo',
            'create' => 'hostCreate',
            'update' => 'hostUpdate',
            'delete' => 'hostDelete',
        ];
        if (!isset($methods[$command])) {
            throw new Registrar_Exception('Unsupported glue operation.');
        }

        $request = ['hostname' => $this->glueHostname($domain, $params['hostname'] ?? null)];
        if ($command === 'create') {
            $request['ipaddress'] = $this->glueIpAddress($params['ipaddress'] ?? null);
        } elseif ($command === 'update') {
            if (isset($params['currentipaddress']) && $params['currentipaddress'] !== '') {
                $request['currentipaddress'] = $this->glueIpAddress($params['currentipaddress']);
            }
            if (isset($params['newipaddress']) && $params['newipaddress'] !== '') {
                $request['newipaddress'] = $this->glueIpAddress($params['newipaddress']);
            }
            if (!isset($request['currentipaddress']) && !isset($request['newipaddress'])) {
                throw new Registrar_Exception('An IP address to add or remove is required.');
            }
        }

        $method = $methods[$command];
        $epp = null;

        try {
            $epp = $this->epp_client();
            if (!is_callable([$epp, $method])) {
                throw new Registrar_Exception('The installed EPP client does not support glue host objects.');
            }

            $result = $epp->{$method}($request);
            if (!is_array($result)) {
                throw new Registrar_Exception('The registry returned an invalid glue response.');
            }
            if (!empty($result['error'])) {
                throw new Registrar_Exception('Glue operation failed: ' . (string) $result['error']);
            }

            $code = (int) ($result['code'] ?? 0);
            $message = $result['msg'] ?? 'Unknown registry response';
            if (is_array($message)) {
                $message = implode(' ', array_map(
                    static fn ($part): string => trim((string) $part),
                    $message
                ));
            }
            $message = trim((string) $message);

            if ($code < 1000 || $code >= 2000) {
                throw new Registrar_Exception(sprintf(
                    'The registry rejected the glue operation (%d): %s',
                    $code,
                    $message !== '' ? $message : 'Unknown registry response'
                ));
            }

            if ($command === 'info' && !is_array($result['addr'] ?? null)) {
                throw new Registrar_Exception('The registry returned invalid glue address data.');
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP ' . $method . ' ' . $request['hostname'] . ': ' .
                    json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            $result['code'] = $code;
            $result['msg'] = $message !== '' ? $message : 'Command completed successfully';

            return $result;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception('Glue operation failed. Please try again later.');
        } finally {
            if ($epp !== null) {
                $this->epp_client_logout($epp);
            }
        }
    }

    private function glueHostname(Registrar_Domain $domain, $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new Registrar_Exception('Glue hostname is required.');
        }

        $hostname = strtolower(rtrim(trim($value), '.'));
        $domainName = strtolower(rtrim($domain->getName(), '.'));
        if (function_exists('idn_to_ascii')) {
            $hostname = idn_to_ascii($hostname, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: '';
            $domainName = idn_to_ascii($domainName, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: '';
        }
        $hostname = strtolower($hostname);
        $domainName = strtolower($domainName);

        if (strlen($hostname) > 253 || !str_ends_with($hostname, '.' . $domainName)) {
            throw new Registrar_Exception('Glue hostname must be within this domain.');
        }
        foreach (explode('.', $hostname) as $label) {
            if (strlen($label) > 63 || !preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label)) {
                throw new Registrar_Exception('Glue hostname is invalid.');
            }
        }

        return $hostname;
    }

    private function glueIpAddress($value): string
    {
        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_IP) === false) {
            throw new Registrar_Exception('A valid IPv4 or IPv6 address is required.');
        }

        return strtolower($value);
    }

    public function getDNSSEC(Registrar_Domain $domain): array
    {
        $this->getLog()->debug('Getting DNSSEC records: ' . $domain->getName());

        try {
            $epp = $this->epp_client();

            $domainName = $domain->getName();
            $domainName = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domainName, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domainName)
                : $domainName;

            $info = $epp->domainInfo([
                'domainname' => $domainName,
            ]);

            if (!empty($info['error'])) {
                throw new Registrar_Exception((string) $info['error']);
            }

            $records = [];
            $dsData = $info['dsData'] ?? [];

            if (!is_array($dsData)) {
                return [];
            }

            foreach ($dsData as $record) {
                if (
                    !is_array($record)
                    || !isset(
                        $record['keyTag'],
                        $record['alg'],
                        $record['digestType'],
                        $record['digest']
                    )
                    || !is_numeric($record['keyTag'])
                    || !is_numeric($record['alg'])
                    || !is_numeric($record['digestType'])
                    || !is_scalar($record['digest'])
                ) {
                    continue;
                }

                $records[] = [
                    'key_tag' => (int) $record['keyTag'],
                    'algorithm' => (int) $record['alg'],
                    'digest_type' => (int) $record['digestType'],
                    'digest' => strtoupper(
                        (string) preg_replace(
                            '/\s+/',
                            '',
                            (string) $record['digest']
                        )
                    ),
                ];
            }

            return $records;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'DNSSEC record lookup failed. Please try again later.'
            );
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    public function updateDNSSEC(Registrar_Domain $domain, array $params): array
    {
        $this->getLog()->debug('Updating DNSSEC for domain: ' . $domain->getName());

        $command = strtolower(trim((string) ($params['command'] ?? '')));

        if (!in_array($command, ['add', 'rem', 'addrem'], true)) {
            throw new Registrar_Exception('Unsupported DNSSEC command.');
        }

        $required = [
            'keyTag_1',
            'alg_1',
            'digestType_1',
            'digest_1',
        ];

        if ($command === 'addrem') {
            $required = array_merge($required, [
                'keyTag_2',
                'alg_2',
                'digestType_2',
                'digest_2',
            ]);
        }

        foreach ($required as $field) {
            if (
                !array_key_exists($field, $params)
                || $params[$field] === ''
                || $params[$field] === null
            ) {
                throw new Registrar_Exception(
                    'Missing required DNSSEC field: ' . $field
                );
            }
        }

        $domainName = $domain->getName();
        $domainName = function_exists('idn_to_ascii')
            ? (idn_to_ascii(
                $domainName,
                IDNA_DEFAULT,
                INTL_IDNA_VARIANT_UTS46
            ) ?: $domainName)
            : $domainName;

        $request = [
            'domainname' => $domainName,
            'command' => $command,
            'keyTag_1' => (int) $params['keyTag_1'],
            'alg_1' => (int) $params['alg_1'],
            'digestType_1' => (int) $params['digestType_1'],
            'digest_1' => strtoupper(trim((string) $params['digest_1'])),
        ];

        if ($command === 'addrem') {
            $request['keyTag_2'] = (int) $params['keyTag_2'];
            $request['alg_2'] = (int) $params['alg_2'];
            $request['digestType_2'] = (int) $params['digestType_2'];
            $request['digest_2'] = strtoupper(
                trim((string) $params['digest_2'])
            );
        }

        $epp = null;

        try {
            $epp = $this->epp_client();

            if (!method_exists($epp, 'domainUpdateDNSSEC')) {
                throw new Registrar_Exception(
                    'The installed EPP client does not support DNSSEC updates.'
                );
            }

            $result = $epp->domainUpdateDNSSEC($request);

            if (!is_array($result)) {
                throw new Registrar_Exception(
                    'The registry returned an invalid DNSSEC response.'
                );
            }

            if (!empty($result['error'])) {
                throw new Registrar_Exception(
                    'DNSSEC update failed: ' . (string) $result['error']
                );
            }

            $code = (int) ($result['code'] ?? 0);
            $message = $result['msg'] ?? 'Unknown registry response';

            if (is_array($message)) {
                $message = implode(' ', array_map(
                    static fn ($part): string => trim((string) $part),
                    $message
                ));
            }

            $message = trim((string) $message);

            if ($code < 1000 || $code >= 2000) {
                throw new Registrar_Exception(
                    sprintf(
                        'The registry rejected the DNSSEC update (%d): %s',
                        $code,
                        $message !== '' ? $message : 'Unknown registry response'
                    )
                );
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    'EPP domainUpdateDNSSEC ' . $domain->getName() . ': ' .
                    json_encode(
                        $result,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    )
                );
            }

            $result['code'] = $code;
            $result['msg'] = $message !== ''
                ? $message
                : 'Command completed successfully';

            return $result;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception(
                'DNSSEC update failed. Please try again later.'
            );
        } finally {
            if ($epp !== null) {
                $this->epp_client_logout($epp);
            }
        }
    }

    /**
     * IIS (.se/.nu) contact update.
     *
     * Address, phone, e-mail and VAT number are updated on the current registrant.
     * A different orgno (organisationsnummer/personnummer) is a holder change: a new
     * registrant contact is created and the domain is moved to it, if allowed by
     * the "Allow Holder Change" setting. Name/org are never changed in place.
     */
    private function modifyContactSe(Registrar_Domain $domain)
    {
        $client = $domain->getContactRegistrar();
        $seFields = $this->getSeContactFields($client);
        $country = strtoupper((string)$client->getCountry());
        $phone = ($cc = preg_replace('/\D+/', '', (string) $client->getTelCc()))
            && ($tel = preg_replace('/\D+/', '', (string) $client->getTel()))
                ? '+' . $cc . '.' . $tel
                : '';

        $params = [
            'type'            => 'loc',
            'firstname'       => (string)$client->getFirstName(),
            'lastname'        => (string)$client->getLastName(),
            'companyname'     => (string)$client->getCompany(),
            'address1'        => (string)$client->getAddress1(),
            'address2'        => (string)$client->getAddress2(),
            'address3'        => '',
            'city'            => (string)$client->getCity(),
            'state'           => (string)$client->getState(),
            'postcode'        => (string)$client->getZip(),
            'country'         => $country,
            'fullphonenumber' => $phone,
            'email'           => (string)$client->getEmail(),
            'orgno'           => $seFields['orgno'],
            'vatno'           => $seFields['vatno'],
        ];

        try {
            $epp = $this->epp_client();
            $domain_name = $domain->getName();
            $domain_name = function_exists('idn_to_ascii')
                ? (idn_to_ascii($domain_name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $domain_name)
                : $domain_name;

            $info = $epp->domainInfo(['domainname' => $domain_name]);
            if (!empty($info['error'])) {
                throw new Registrar_Exception((string)$info['error']);
            }
            $registrant = (string)($info['registrant'] ?? '');
            if ($registrant === '') {
                throw new Registrar_Exception('The domain has no registrant at IIS.');
            }

            $current = $epp->contactInfoSe($registrant);
            if (!empty($current['error'])) {
                throw new Registrar_Exception((string)$current['error']);
            }

            $normOrgno = fn($v) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$v));
            $newOrgno = '[' . $country . ']' . $seFields['orgno'];

            // The orgno is the holder's legal identity. Name/org differences alone are
            // not treated as a holder change, since contacts created elsewhere (e.g. by
            // WHMCS) may format the name differently.
            $holderChanged = $current['orgno'] !== '' && $normOrgno($current['orgno']) !== $normOrgno($newOrgno);

            if ($holderChanged) {
                if (empty($this->config['se_holder_change'])) {
                    throw new Registrar_Exception(
                        'The Company Number differs from the registrant\'s orgno at IIS. '
                        . 'This is a holder change; enable "IIS (.se/.nu) Allow Holder Change" or perform it manually.'
                    );
                }

                $newId = $this->seContactId();
                $create = $epp->contactCreate(['id' => $newId] + $params);
                if (!empty($create['error'])) {
                    throw new Registrar_Exception((string)$create['error']);
                }
                $newId = (string)($create['id'] ?? '') !== '' ? (string)$create['id'] : $newId;

                $result = $epp->domainChangeRegistrant($domain_name, $newId);
                $logLabel = 'EPP domainChangeRegistrant';
            } else {
                $result = $epp->contactUpdate(['id' => $registrant] + $params);
                $logLabel = 'EPP contactUpdate';
            }

            if (!empty($result['error'])) {
                throw new Registrar_Exception((string)$result['error']);
            }

            if (!empty($this->config['debug_log'])) {
                $this->getLog()->debug(
                    $logLabel . ' ' . $domain->getName() . ': ' .
                    json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                );
            }

            return true;
        } catch (Registrar_Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new Registrar_Exception('Contact update failed. Please try again later.');
        } finally {
            if (isset($epp)) {
                $this->epp_client_logout($epp);
            }
        }
    }

    /** IIS contact IDs: random part plus "-PREFIX", at most 16 characters (EPP clIDType). */
    private function seContactId(): string
    {
        $prefix = strtoupper(trim((string)($this->config['registrarprefix'] ?? '')));
        if ($prefix === '') {
            return $this->epp_random_contact_id(10);
        }
        if (strlen($prefix) > 12) {
            throw new Registrar_Exception('Object ID Prefix is too long for IIS contact IDs (max 12 characters, 16 including the random part).');
        }

        return $this->epp_random_contact_id(min(10, 15 - strlen($prefix))) . '-' . $prefix;
    }

    /**
     * IIS (.se/.nu) holder identifiers.
     *
     * orgno: the Company Number field, used for both organisationsnummer (companies)
     * and personnummer (private holders). Swedish numbers are normalised to
     * NNNNNN-NNNN; SeEpp adds the "[CC]" prefix itself.
     * vatno: the client's Company VAT field as entered, never derived from orgno.
     */
    private function getSeContactFields(Registrar_Domain_Contact $contact): array
    {
        global $di;

        $client = [];
        $order = $this->_order ?? null;
        $clientId = is_object($order) && method_exists($order, 'getClientId')
            ? $order->getClientId()
            : (is_object($order) ? ($order->client_id ?? null) : null);
        if (!empty($clientId) && isset($di['pdo'])) {
            $statement = $di['pdo']->prepare('SELECT * FROM client WHERE id = :id LIMIT 1');
            $statement->execute(['id' => (int)$clientId]);
            $client = $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
        }

        $isCompany = trim((string)$contact->getCompany()) !== '';

        // FOSSBilling's Company Number field holds the organisationsnummer for
        // companies and the personnummer for private holders.
        $orgno = trim((string)$contact->getCompanyNumber());

        if ($orgno === '') {
            throw new Registrar_Exception($isCompany
                ? 'IIS requires the organisation number in the Company Number field.'
                : 'IIS requires the personal identity number in the Company Number field.');
        }

        if (strtoupper((string)$contact->getCountry()) === 'SE') {
            $digits = preg_replace('/\D+/', '', $orgno);
            // Accept 12-digit forms (YYYYMMDDNNNN / 16NNNNNNNNNN) by dropping the century.
            if (strlen($digits) === 12) {
                $digits = substr($digits, 2);
            }
            if (strlen($digits) !== 10) {
                throw new Registrar_Exception('Swedish personal/organisation number must have 10 digits (NNNNNN-NNNN).');
            }
            $orgno = substr($digits, 0, 6) . '-' . substr($digits, 6);
        }

        $vatno = $isCompany ? strtoupper(str_replace(' ', '', trim((string)($client['company_vat'] ?? '')))) : '';

        return [
            'orgno' => $orgno,
            'vatno' => $vatno,
        ];
    }

    private function getRoContactFields(Registrar_Domain_Contact $contact): array
    {
        global $di;

        // The associated order identifies the client; never guess by contact email.
        $order = $this->_order;
        $clientId = is_object($order) && method_exists($order, 'getClientId')
            ? $order->getClientId()
            : ($order->client_id ?? null);
        if (empty($clientId) || !isset($di['pdo'])) {
            throw new Registrar_Exception('RoTLD registration requires the associated FOSSBilling client order.');
        }
        $statement = $di['pdo']->prepare('SELECT * FROM client WHERE id = :id LIMIT 1');
        $statement->execute(['id' => (int)$clientId]);
        $client = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!$client) {
            throw new Registrar_Exception('The RoTLD holder client profile could not be found.');
        }

        $company = trim((string)$contact->getCompany());
        $values = [
            'person_type' => $company !== '' ? 'c' : 'p',
            'cnp_fiscal_code' => $company !== ''
                ? trim((string)($client['company_vat'] ?? ''))
                : trim((string)$contact->getDocumentNr()),
            'registration_number' => trim((string)$contact->getCompanyNumber()),
        ];
        $mappings = [
            'person_type' => $this->config['ro_person_type_field'],
            'cnp_fiscal_code' => $this->config['ro_fiscal_code_field'],
            'registration_number' => $this->config['ro_registration_number_field'],
        ];
        foreach ($mappings as $field => $source) {
            $source = trim((string)$source);
            if ($source === '' || $source === 'auto') {
                continue;
            }
            if ($source === 'document_nr') {
                $value = trim((string)$contact->getDocumentNr());
            } else if (in_array($source, ['company_vat', 'company_number'], true)
                || preg_match('/^custom_(?:[1-9]|1[0-9]|20)$/D', $source)) {
                $value = trim((string)($client[$source] ?? ''));
            } else {
                throw new Registrar_Exception('Invalid RoTLD client-field mapping: ' . $source);
            }
            if ($value !== '') {
                $values[$field] = $value;
            }
        }
        $values['person_type'] = strtolower($values['person_type']);
        if (!in_array($values['person_type'], ['p', 'ap', 'nc', 'c', 'gi', 'pi', 'o'], true)) {
            throw new Registrar_Exception('RoTLD person type must be p, ap, nc, c, gi, pi or o.');
        }
        if (!in_array($values['person_type'], ['p', 'ap'], true) && $company === '') {
            throw new Registrar_Exception('A legal entity name is required in the holder Company Name field.');
        }
        if (strtoupper((string)$contact->getCountry()) === 'RO') {
            if ($values['cnp_fiscal_code'] === '') {
                throw new Registrar_Exception('CNP / fiscal code is required for Romanian holders.');
            }
            if ($values['person_type'] === 'c' && $values['registration_number'] === '') {
                throw new Registrar_Exception('Company registration number is required for Romanian companies.');
            }
        }

        return $values;
    }

    private function getPtValidation(array $contact): array
    {
        global $di;

        $extensions = $di['mod_service']('extension');

        $moduleActive = $extensions->isExtensionActive(
            'mod',
            'registrar'
        ) || $extensions->isExtensionActive(
            'mod',
            'domaincontactvalidation'
        );

        if (!$moduleActive) {
            throw new Registrar_Exception(
                'PT contact operations require Registrar or '
                . 'DomainContactValidation to be active.'
            );
        }

        $email = trim((string) ($contact['email'] ?? ''));
        $statement = $di['pdo']->prepare(
            'SELECT id FROM client WHERE email = :email LIMIT 2'
        );
        $statement->execute(['email' => $email]);
        $clientIds = $statement->fetchAll(\PDO::FETCH_COLUMN);
        if (count($clientIds) !== 1) {
            throw new Registrar_Exception('Cannot identify a unique FOSSBilling client for the PT contact email.');
        }
        $clientId = $clientIds[0];

        $statement = $di['pdo']->prepare(
            'SELECT is_validated, validation_method
             FROM domain_contact_validation
             WHERE client_id = :client_id
             ORDER BY validation_checked_at DESC
             LIMIT 1'
        );
        $statement->execute(['client_id' => $clientId]);

        $validation = $statement->fetch(\PDO::FETCH_ASSOC);

        return self::ptAttestation($contact, $validation ?: []);
    }

    private static function ptAttestation(array $contact, array $validation): array
    {
        // The date is part of the manual approval, not validation_checked_at:
        // generic email workflows can refresh the latter independently.
        $fields = ['type', 'firstname', 'lastname', 'companyname', 'address1', 'address2',
            'address3', 'city', 'state', 'postcode', 'country', 'fullphonenumber', 'email', 'vat'];
        $data = [];
        foreach ($fields as $field) {
            $data[$field] = (string) ($contact[$field] ?? '');
        }
        // Use the full name as transmitted by the EPP contact command.
        $data['firstname'] .= ' ' . $data['lastname'];
        unset($data['lastname']);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $method = (string) ($validation['validation_method'] ?? '');
        $date = null;
        if (preg_match('/\Apt_full_verified:(\d{4}-\d{2}-\d{2}):([a-f0-9]{64})\z/', $method, $match)
            && hash_equals($hash, $match[2])) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $match[1], new \DateTimeZone('UTC'));
            if ($parsed !== false && $parsed->format('Y-m-d') === $match[1]) {
                $date = $parsed;
            }
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ((int) ($validation['is_validated'] ?? 0) !== 1
            || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)
            || trim($data['fullphonenumber']) === ''
            || $date === null || $date > $now || $date->modify('+3 years') <= $now) {
            throw new Registrar_Exception(
                'PT contact requires current full manual verification. After checking identity, '
                . 'contact data, email and telephone, record method pt_full_verified:YYYY-MM-DD:' . $hash
                . ' (actual UTC verification date).'
            );
        }

        return [
            'validated' => 'true',
            'validatedDate' => $date->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public function epp_client()
    {
        $profile = $this->config['registry_profile'] ?? 'generic';

        if ($profile === 'SE' && class_exists('Registrar_Adapter_EPP_SeClient', false)) {
            $epp = new Registrar_Adapter_EPP_SeClient();
            $epp->registryLock = ($this->config['se_registry_lock'] ?? '') !== '';
        } else {
            $epp = EppRegistryFactory::create($profile);
        }

        if (!empty($this->config['debug_log'])) {
            if (
                !class_exists(\Monolog\Logger::class)
                || !class_exists(\Monolog\Handler\RotatingFileHandler::class)
                || !class_exists(\Monolog\Formatter\LineFormatter::class)
            ) {
                throw new Registrar_Exception(
                    'EPP debug logging requires monolog/monolog.'
                );
            }

            $logPath = trim((string) ($this->config['debug_log_path'] ?? ''));
            $epp->setLogPath($logPath !== '' ? $logPath : __DIR__ . '/../log');
        } else {
            $epp->disableLogging();
        }

        $tls_version = '1.2';
        if (!empty($this->config['tls_version'])) {
            $tls_version = '1.3';
        }
        
        $verify_peer = false;
        if ($this->config['verify_peer'] == 'on') {
            $verify_peer = true;
        }

        $moduleDir = __DIR__;

        $certPath = trim($this->config['local_cert'] ?? '');
        $keyPath  = trim($this->config['local_pk'] ?? '');

        if ($certPath === '' || $keyPath === '') {
            throw new Registrar_Exception('Client certificate and private key are required.');
        }

        if ($certPath[0] !== '/' && !preg_match('~^[A-Za-z]:[\\\\/]~', $certPath)) {
            $certPath = $moduleDir . '/' . $certPath;
        }
        if ($keyPath[0] !== '/' && !preg_match('~^[A-Za-z]:[\\\\/]~', $keyPath)) {
            $keyPath = $moduleDir . '/' . $keyPath;
        }

        $certPath = realpath($certPath);
        $keyPath  = realpath($keyPath);

        if ($certPath === false || $keyPath === false) {
            throw new Registrar_Exception(
                'EPP TLS certificate or key not found or not readable. '
                . 'cert=' . ($certPath ?: 'false') . ' key=' . ($keyPath ?: 'false')
            );
        }

        $info = [
            'host'    => $this->config['host'] ?? '',
            'port'    => (int)($this->config['port'] ?? 700),
            'timeout' => 30,
            'tls'     => $tls_version ?? '1.2',
            'bind'    => false,
            'bindip'  => '1.2.3.4:0',
            'verify_peer'      => !empty($verify_peer),
            'verify_peer_name' => false,
            'cafile'           => $this->config['cafile'] ?? '',
            'local_cert' => $certPath,
            'local_pk' => $keyPath,
            'passphrase'       => $this->config['passphrase'] ?? '',
            'allow_self_signed'=> true,
        ];
        if ($profile === 'generic') {
            $rawObjects = $this->config['login_objects'] ?? '';

            if (is_array($rawObjects)) {
                $info['loginObjects'] = array_values(array_filter(array_map('trim', $rawObjects)));
            } else {
                $info['loginObjects'] = trim($rawObjects) !== ''
                    ? array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $rawObjects))))
                    : [
                        'urn:ietf:params:xml:ns:domain-1.0',
                        'urn:ietf:params:xml:ns:contact-1.0',
                        'urn:ietf:params:xml:ns:host-1.0',
                    ];
            }

            $epp->setLoginObjects($info['loginObjects']);

            $rawExtensions = $this->config['login_extensions'] ?? '';

            if (is_array($rawExtensions)) {
                $info['loginExtensions'] = array_values(array_filter(array_map('trim', $rawExtensions)));
            } else {
                $info['loginExtensions'] = trim($rawExtensions) !== ''
                    ? array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $rawExtensions))))
                    : [
                        'urn:ietf:params:xml:ns:secDNS-1.1',
                        'urn:ietf:params:xml:ns:rgp-1.0',
                    ];
            }

            $epp->setLoginExtensions($info['loginExtensions']);
        }

        if (empty($info['host']) || empty($info['port'])) {
            throw new Registrar_Exception('EPP host/port not configured');
        }

        $epp->connect($info);

        $login = $epp->login([
            'clID'   => $this->config['clid'] ?? '',
            'pw'     => $this->config['pw'] ?? '',
            'prefix' => $this->config['registrarprefix'] ?? 'epp',
        ]);

        if (isset($login['error'])) {
            throw new Registrar_Exception('Login Error: ' . $login['error']);
        }

        return $epp;
    }

    public function epp_client_logout($epp)
    {
        try { $epp->logout(); } catch (\Throwable $e) {}
    }
    
    public function epp_random_contact_id(int $len = 10): string {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return strtoupper($out);
    }

    public function epp_random_auth_pw(int $len = 16): string {
        $result = '';
        $uppercaseChars = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
        $lowercaseChars = "abcdefghijklmnopqrstuvwxyz";
        $numbers = "1234567890";
        $specialSymbols = "!=+-";
        $minLength = 16;
        $maxLength = 16;
        $length = mt_rand($minLength, $maxLength);

        // Include at least one character from each set
        $result .= $uppercaseChars[mt_rand(0, strlen($uppercaseChars) - 1)];
        $result .= $lowercaseChars[mt_rand(0, strlen($lowercaseChars) - 1)];
        $result .= $numbers[mt_rand(0, strlen($numbers) - 1)];
        $result .= $specialSymbols[mt_rand(0, strlen($specialSymbols) - 1)];

        // Append random characters to reach the desired length
        while (strlen($result) < $length) {
            $chars = $uppercaseChars . $lowercaseChars . $numbers . $specialSymbols;
            $result .= $chars[mt_rand(0, strlen($chars) - 1)];
        }

        return $result;
    }
}
