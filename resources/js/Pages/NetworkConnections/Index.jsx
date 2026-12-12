
import { Head, Link, router, usePage, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './NetworkConnections.css';
import NetworkRecords from './NetworkRecords';

function formatDate(value) {
    if (!value) return 'Never';

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return 'Unknown';

    return date.toLocaleString();
}

function StatusBadge({ status, provider }) {
    const normalized = String(status || 'pending').toLowerCase();
    const isMikrotik = provider === 'mikrotik';

    const labels = {
        active: isMikrotik ? 'Router connected' : 'Previously authenticated',
        pending: isMikrotik ? 'Awaiting heartbeat' : 'Not tested',
        inactive: 'Inactive',
        error: isMikrotik ? 'Router connection error' : 'Authentication error',
    };

    return (
        <span className={`nc-status nc-status-${normalized}`}>
            <span className="nc-status-dot" />
            {labels[normalized] || normalized}
        </span>
    );
}

function FormField({
    label,
    name,
    value,
    onChange,
    error,
    placeholder,
    type = 'text',
    required = false,
    help,
}) {
    const id = `nc-${name}`;

    return (
        <div className="nc-form-field">
            <label htmlFor={id}>
                {label}
                {required && <span className="nc-required"> *</span>}
            </label>

            <input
                id={id}
                type={type}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                autoComplete="off"
                required={required}
                aria-invalid={Boolean(error)}
            />

            {help && <small className="nc-field-help">{help}</small>}

            {error && (
                <small className="nc-field-error" role="alert">
                    {error}
                </small>
            )}
        </div>
    );
}

function OmadaSettingsForm({ integration }) {
    const form = useForm({
        controller_url: integration.controller_url || '',
        controller_version: integration.controller_version || '',
        controller_site_id: integration.controller_site_id || '',
        controller_id: integration.controller_id || '',
        api_region: integration.api_region || '',
        hotspot_username: integration.credential_username || '',
        hotspot_password: '',
    });

    const submit = (event) => {
        event.preventDefault();

        form.put(`/network-connections/${integration.id}/settings`, {
            preserveScroll: true,
            onSuccess: () => {
                form.setData('hotspot_password', '');
            },
        });
    };

    return (
        <section className="nc-settings-section">
            <div className="nc-settings-heading">
                <div>
                    <h3>Omada Integration Configuration</h3>
                    <p>
                        Configure the Omada Cloud API connection and
                        Hotspot Operator authentication credentials.
                    </p>
                </div>

                <span className="nc-settings-lock">SECURE SETTINGS</span>
            </div>

            <form onSubmit={submit}>
                <div className="nc-form-grid">
                    <FormField
                        label="Controller API URL"
                        name="controller_url"
                        value={form.data.controller_url}
                        onChange={(value) => form.setData('controller_url', value)}
                        error={form.errors.controller_url}
                        placeholder="https://euw1-api-omada-essential-controller.tplinkcloud.com"
                        required
                        help="Tumia Omada Cloud API endpoint, si device inform URL."
                    />

                    <FormField
                        label="Controller Version"
                        name="controller_version"
                        value={form.data.controller_version}
                        onChange={(value) => form.setData('controller_version', value)}
                        error={form.errors.controller_version}
                        placeholder="6.3.0.200"
                    />

                    <FormField
                        label="Controller ID"
                        name="controller_id"
                        value={form.data.controller_id}
                        onChange={(value) => form.setData('controller_id', value)}
                        error={form.errors.controller_id}
                        placeholder="Omada Controller ID"
                        required
                    />

                    <FormField
                        label="API Region"
                        name="api_region"
                        value={form.data.api_region}
                        onChange={(value) => form.setData('api_region', value)}
                        error={form.errors.api_region}
                        placeholder="euw1"
                        required
                    />

                    <FormField
                        label="Omada Controller Site ID"
                        name="controller_site_id"
                        value={form.data.controller_site_id}
                        onChange={(value) => form.setData('controller_site_id', value)}
                        error={form.errors.controller_site_id}
                        placeholder="Leave blank until the actual site ID is known"
                        help="Hii si NACPASI Site ID. Usibuni thamani yake."
                    />

                    <FormField
                        label="Hotspot Operator Username"
                        name="hotspot_username"
                        value={form.data.hotspot_username}
                        onChange={(value) => form.setData('hotspot_username', value)}
                        error={form.errors.hotspot_username}
                        placeholder="Omada Hotspot Operator username"
                        required
                    />

                    <FormField
                        label="Hotspot Operator Password"
                        name="hotspot_password"
                        type="password"
                        value={form.data.hotspot_password}
                        onChange={(value) => form.setData('hotspot_password', value)}
                        error={form.errors.hotspot_password}
                        placeholder="Enter new password or leave blank"
                        help="Password ya zamani itabaki ikiwa utaacha sehemu hii tupu."
                    />
                </div>

                <div className="nc-settings-footer">
                    <p>
                        <strong>Security:</strong> Password inasimbwa
                        (encrypted) kabla ya kuhifadhiwa. Haitarudishwa
                        kwenye frontend.
                    </p>

                    <button
                        type="submit"
                        className="nc-save-button"
                        disabled={form.processing}
                    >
                        {form.processing ? (
                            <>
                                <span className="nc-spinner" />
                                Saving Configuration...
                            </>
                        ) : (
                            'Save Omada Configuration'
                        )}
                    </button>
                </div>
            </form>
        </section>
    );
}

function MikroTikRegistrationForm({ sites }) {
    const form = useForm({
        site_id: '',
        name: 'NACPASI MikroTik Router',
        model: 'hEX S E60iUGS',
        mac_address: '',
        serial_number: '',
    });

    const submit = (event) => {
        event.preventDefault();

        form.post('/network-connections/mikrotik', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    if (!sites.length) {
        return (
            <section className="nc-settings-section">
                <div className="nc-settings-heading">
                    <div>
                        <h3>MikroTik Router Registration</h3>
                        <p>
                            No sites are currently available to your account
                            for router registration.
                        </p>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section className="nc-settings-section">
            <div className="nc-settings-heading">
                <div>
                    <h3>Register MikroTik Router</h3>
                    <p>
                        Register a router under a NACPASI site and generate
                        its API credential.
                    </p>
                </div>

                <span className="nc-settings-lock">MIKROTIK</span>
            </div>

            <form onSubmit={submit}>
                <div className="nc-form-grid">
                    <div className="nc-form-field">
                        <label htmlFor="mikrotik-site">
                            NACPASI Site <span className="nc-required">*</span>
                        </label>

                        <select
                            id="mikrotik-site"
                            value={form.data.site_id}
                            onChange={(event) =>
                                form.setData('site_id', event.target.value)
                            }
                            required
                            aria-invalid={Boolean(form.errors.site_id)}
                        >
                            <option value="">Select site</option>

                            {sites.map((site) => (
                                <option key={site.id} value={site.id}>
                                    {site.name}
                                </option>
                            ))}
                        </select>

                        {form.errors.site_id && (
                            <small className="nc-field-error" role="alert">
                                {form.errors.site_id}
                            </small>
                        )}
                    </div>

                    <FormField
                        label="Router Name"
                        name="mikrotik-name"
                        value={form.data.name}
                        onChange={(value) => form.setData('name', value)}
                        error={form.errors.name}
                        required
                    />

                    <FormField
                        label="Router Model"
                        name="mikrotik-model"
                        value={form.data.model}
                        onChange={(value) => form.setData('model', value)}
                        error={form.errors.model}
                        required
                    />

                    <FormField
                        label="Router MAC Address"
                        name="mikrotik-mac"
                        value={form.data.mac_address}
                        onChange={(value) => form.setData('mac_address', value)}
                        error={form.errors.mac_address}
                        placeholder="AA:BB:CC:DD:EE:FF"
                        help="Optional. Enter the router MAC address if already known."
                    />

                    <FormField
                        label="Serial Number"
                        name="mikrotik-serial"
                        value={form.data.serial_number}
                        onChange={(value) => form.setData('serial_number', value)}
                        error={form.errors.serial_number}
                        help="Optional."
                    />
                </div>

                <div className="nc-settings-footer">
                    <p>
                        A unique API token will be generated after successful
                        registration. It will only be displayed once.
                    </p>

                    <button
                        type="submit"
                        className="nc-save-button"
                        disabled={form.processing}
                    >
                        {form.processing ? (
                            <>
                                <span className="nc-spinner" />
                                Registering Router...
                            </>
                        ) : (
                            'Register MikroTik Router'
                        )}
                    </button>
                </div>
            </form>
        </section>
    );
}

function Capability({ available = false, title, description }) {
    return (
        <div className="nc-capability">
            <span
                className={`nc-capability-indicator ${
                    available ? 'available' : 'unavailable'
                }`}
            />

            <div>
                <strong>{title}</strong>
                <small>{description}</small>
            </div>
        </div>
    );
}

function MikroTikRouterInformation({ integration }) {
    const device = integration.router_device || null;

    const details = [
        {
            label: 'Router Name',
            value: device?.name || integration.name,
        },
        {
            label: 'Router Model',
            value: device?.model || 'Not recorded',
        },
        {
            label: 'Router MAC Address',
            value: device?.mac_address || 'Not recorded',
        },
        {
            label: 'Router IP Address',
            value: device?.ip_address || 'Not reported',
        },
        {
            label: 'Router Device Status',
            value: device?.status || 'offline',
        },
        {
            label: 'Last Heartbeat',
            value: formatDate(device?.last_seen_at),
        },
        {
            label: 'Last Server Connection',
            value: formatDate(integration.last_connected_at),
        },
    ];

    return (
        <div className="nc-information-grid">
            {details.map((item) => (
                <div className="nc-information" key={item.label}>
                    <span>{item.label}</span>
                    <strong>{item.value}</strong>
                </div>
            ))}
        </div>
    );
}

function IntegrationCard({
    integration,
    lastTest,
    onTest,
    testing,
    canManageCredentials,
}) {
    const isOmada = integration.provider === 'omada';
    const isMikrotik = integration.provider === 'mikrotik';

    const testResult =
        lastTest?.integration_id === integration.id
            ? lastTest
            : null;

    return (
        <section className="nc-card">
            <div className="nc-card-top">
                <div className="nc-provider">
                    <div className="nc-provider-logo">
                        {isOmada ? 'O' : isMikrotik ? 'M' : 'N'}
                    </div>

                    <div>
                        <span className="nc-eyebrow">
                            {isMikrotik
                                ? 'MIKROTIK ROUTER'
                                : isOmada
                                    ? 'OMADA CONTROLLER'
                                    : `${String(integration.provider || 'network').toUpperCase()} INTEGRATION`}
                        </span>

                        <h2>{integration.name}</h2>

                        <p>
                            {integration.organization?.name || 'Organization'}
                            {' / '}
                            {integration.site?.name || 'Site'}
                        </p>
                    </div>
                </div>

                <StatusBadge
                    status={integration.status}
                    provider={integration.provider}
                />
            </div>

            <div className="nc-card-divider" />

            {isMikrotik ? (
                <MikroTikRouterInformation integration={integration} />
            ) : (
                <div className="nc-information-grid">
                    <div className="nc-information">
                        <span>Controller API URL</span>
                        <strong className="nc-url">
                            {integration.controller_url || 'Not configured'}
                        </strong>
                    </div>

                    <div className="nc-information">
                        <span>Configured Version</span>
                        <strong>
                            {integration.controller_version || 'Not configured'}
                        </strong>
                    </div>

                    <div className="nc-information">
                        <span>NACPASI Site</span>
                        <strong>
                            {integration.site?.name || 'Not assigned'}
                        </strong>
                    </div>

                    <div className="nc-information">
                        <span>Omada Controller Site ID</span>
                        <strong>
                            {integration.controller_site_id || 'Not mapped'}
                        </strong>
                    </div>

                    <div className="nc-information">
                        <span>Controller ID Configuration</span>
                        <strong>
                            {integration.controller_id_configured
                                ? 'Configured'
                                : 'Missing'}
                        </strong>
                    </div>

                    <div className="nc-information">
                        <span>Last Successful Authentication</span>
                        <strong>
                            {formatDate(integration.last_connected_at)}
                        </strong>
                    </div>
                </div>
            )}

            {isOmada && canManageCredentials && (
                <OmadaSettingsForm integration={integration} />
            )}

            {isOmada && (
                <div className="nc-test-section">
                    <div className="nc-test-heading">
                        <div>
                            <h3>API Authentication Test</h3>
                            <p>
                                Sends a fresh login request to the Omada
                                controller API.
                            </p>
                        </div>

                        <button
                            type="button"
                            className="nc-test-button"
                            onClick={() => onTest(integration.id)}
                            disabled={testing}
                        >
                            {testing ? (
                                <>
                                    <span className="nc-spinner" />
                                    Testing...
                                </>
                            ) : (
                                <>
                                    <span>↻</span>
                                    Test Connection
                                </>
                            )}
                        </button>
                    </div>

                    {testResult && (
                        <div
                            className={`nc-test-result ${
                                testResult.success ? 'success' : 'failure'
                            }`}
                        >
                            <div className="nc-result-icon">
                                {testResult.success ? '✓' : '!'}
                            </div>

                            <div className="nc-result-content">
                                <strong>
                                    {testResult.success
                                        ? 'Authentication Successful'
                                        : 'Authentication Failed'}
                                </strong>

                                <p>{testResult.message}</p>

                                <div className="nc-result-meta">
                                    <span>
                                        Response time: {testResult.latency_ms} ms
                                    </span>

                                    <span>
                                        Tested: {formatDate(testResult.tested_at)}
                                    </span>
                                </div>
                            </div>
                        </div>
                    )}

                    {!testResult && integration.last_error && (
                        <div className="nc-previous-error">
                            <strong>Last recorded error</strong>
                            <p>{integration.last_error}</p>
                        </div>
                    )}
                </div>
            )}

            <div className="nc-capability-section">
                <h3>Integration Capabilities</h3>

                <div className="nc-capability-grid">
                    {isMikrotik ? (
                        <>
                            <Capability
                                title="Router Heartbeat"
                                description="Reports router connectivity to NACPASI"
                            />

                            <Capability
                                title="Command Polling"
                                description="Router retrieves pending commands"
                            />

                            <Capability
                                title="Client Authorization"
                                description="Router executes and acknowledges access"
                            />

                            <Capability
                                title="Session Disconnection"
                                description="Router enforces session expiry"
                            />
                        </>
                    ) : (
                        <>
                            <Capability
                                available
                                title="API Login"
                                description="Omada authentication test available"
                            />

                            <Capability
                                title="Client Authorization"
                                description="Requires verified provider execution"
                            />

                            <Capability
                                title="Client Disconnection"
                                description="Requires verified disconnect support"
                            />

                            <Capability
                                title="Live Device Discovery"
                                description="Controller dependent"
                            />
                        </>
                    )}
                </div>
            </div>
        </section>
    );
}

export default function Index({
    integrations = [],
    canManageCredentials = false,
    canManageDevices = false,
    availableSites = [],
    records = {},
}) {
    const { flash = {} } = usePage().props;

    const [testingId, setTestingId] = useState(null);
    const [tokenCopied, setTokenCopied] = useState(false);
    const [copyError, setCopyError] = useState('');

    const lastTest = flash.connection_test || null;
    const routerToken = flash.mikrotik_router_token || null;

    const testConnection = (integrationId) => {
        if (testingId !== null) return;

        setTestingId(integrationId);

        router.post(
            `/network-connections/${integrationId}/test`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setTestingId(null),
            }
        );
    };

    const copyRouterToken = async () => {
        if (!routerToken) return;

        try {
            if (!navigator.clipboard?.writeText) {
                throw new Error('Clipboard API unavailable');
            }

            await navigator.clipboard.writeText(routerToken);
            setTokenCopied(true);
            setCopyError('');
        } catch {
            setTokenCopied(false);
            setCopyError(
                'Automatic copy failed. Select the token field and copy it manually.'
            );
        }
    };

    const successfulTests = lastTest?.success ? 1 : 0;

    return (
        <AuthenticatedLayout>
            <Head title="Network Connections" />

            <div className="nc-page">
                <div className="nc-breadcrumb">
                    <Link href="/dashboard">Dashboard</Link>
                    <span>/</span>
                    <span>Network Connections</span>
                </div>

                <div className="nc-page-heading">
                    <div>
                        <span className="nc-eyebrow">
                            NETWORK INFRASTRUCTURE
                        </span>

                        <h1>Network Connection Monitor</h1>

                        <p>
                            Monitor NACPASI network integrations, router
                            connectivity and external controller authentication.
                        </p>
                    </div>

                    <div className="nc-heading-icon">⌁</div>
                </div>

                <div className="nc-notice">
                    <span className="nc-notice-icon">ⓘ</span>

                    <p>
                        <strong>Important:</strong> Omada uses controller API
                        authentication. MikroTik uses router-initiated
                        communication with NACPASI. A registered MikroTik
                        router is not considered online until a valid heartbeat
                        is received.
                    </p>
                </div>

                {flash.success && (
                    <div className="nc-flash-success" role="status">
                        {flash.success}
                    </div>
                )}

                {flash.error && (
                    <div className="nc-previous-error" role="alert">
                        {flash.error}
                    </div>
                )}

                {canManageDevices && (
                    <MikroTikRegistrationForm sites={availableSites} />
                )}

                {routerToken && (
                    <section className="nc-settings-section">
                        <div className="nc-settings-heading">
                            <div>
                                <h3>MikroTik API Token</h3>
                                <p>
                                    This token is displayed once. Copy and
                                    store it securely before leaving this page.
                                </p>
                            </div>

                            <span className="nc-settings-lock">
                                ONE-TIME SECRET
                            </span>
                        </div>

                        <textarea
                            className="nc-token-field"
                            readOnly
                            rows={3}
                            value={routerToken}
                            onFocus={(event) => event.target.select()}
                            aria-label="MikroTik API token"
                        />

                        <div className="nc-settings-footer">
                            <p>
                                Never share this token publicly. It is used
                                to authenticate your router with NACPASI.
                            </p>

                            <button
                                type="button"
                                className="nc-save-button"
                                onClick={copyRouterToken}
                            >
                                {tokenCopied ? 'Token Copied' : 'Copy Router Token'}
                            </button>
                        </div>

                        {copyError && (
                            <small className="nc-field-error" role="alert">
                                {copyError}
                            </small>
                        )}
                    </section>
                )}

                <div className="nc-summary">
                    <div className="nc-summary-card">
                        <span>Configured Integrations</span>
                        <strong>{integrations.length}</strong>
                        <small>Network integrations registered in NACPASI</small>
                    </div>

                    <div className="nc-summary-card">
                        <span>Successful Latest Omada Test</span>
                        <strong>{successfulTests}</strong>
                        <small>
                            {lastTest
                                ? 'Latest test result in this session'
                                : 'No test result in this session'}
                        </small>
                    </div>

                    <div className="nc-summary-card">
                        <span>Management Providers</span>
                        <strong>
                            {new Set(
                                integrations.map((item) => item.provider)
                            ).size}
                        </strong>
                        <small>Distinct network providers</small>
                    </div>
                </div>

                <div className="nc-section-heading">
                    <div>
                        <h2>Registered Network Integrations</h2>
                        <p>
                            Monitor your Omada controllers and MikroTik routers.
                        </p>
                    </div>

                    <span className="nc-count">
                        {integrations.length} integration(s)
                    </span>
                </div>

                {integrations.length === 0 ? (
                    <div className="nc-empty">
                        <div>⌁</div>
                        <h3>No network integrations registered</h3>
                        <p>
                            Network integrations will appear here after
                            they are configured for a site.
                        </p>
                    </div>
                ) : (
                    <div className="nc-integrations">
                        {integrations.map((integration) => (
                            <IntegrationCard
                                key={integration.id}
                                integration={integration}
                                lastTest={lastTest}
                                onTest={testConnection}
                                testing={testingId === integration.id}
                                canManageCredentials={canManageCredentials}
                            />
                        ))}
                    </div>
                )}

                <NetworkRecords records={records} />

                <div className="nc-footer-note">
                    <strong>Security</strong>
                    <p>
                        Controller credentials, router API tokens and session
                        cookies are handled on the server. Secrets must never
                        be included in integration records or frontend props.
                    </p>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
