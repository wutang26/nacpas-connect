import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './MikroTik.css';

function formatDate(value) {
    if (!value) return 'Never';

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return 'Unknown';

    return date.toLocaleString();
}

function Status({ value }) {
    const status = String(value || 'pending').toLowerCase();

    const labels = {
        online: 'Online',
        active: 'Connected',
        pending: 'Awaiting heartbeat',
        offline: 'Offline',
        error: 'Connection error',
        inactive: 'Inactive',
    };

    const normalized = ['online', 'active'].includes(status)
        ? 'online'
        : ['pending'].includes(status)
            ? 'pending'
            : 'offline';

    return (
        <span className={`mt-status mt-status-${normalized}`}>
            <span />
            {labels[status] || status}
        </span>
    );
}

function Field({ label, name, value, onChange, error, required, placeholder, help }) {
    return (
        <div className="mt-field">
            <label htmlFor={`mt-${name}`}>
                {label}{required && <span className="mt-required"> *</span>}
            </label>

            <input
                id={`mt-${name}`}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder || ''}
                required={required}
                autoComplete="off"
                aria-invalid={Boolean(error)}
            />

            {help && <small>{help}</small>}
            {error && <small className="mt-error">{error}</small>}
        </div>
    );
}

function RegistrationForm({ sites }) {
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

    return (
        <section className="mt-panel">
            <div className="mt-panel-heading">
                <div>
                    <span className="mt-eyebrow">NEW NETWORK DEVICE</span>
                    <h2>Register MikroTik Router</h2>
                    <p>Register a router and generate its unique API token.</p>
                </div>
                <span className="mt-lock">SECURE REGISTRATION</span>
            </div>

            {sites.length === 0 ? (
                <div className="mt-empty-inline">
                    No sites are available for router registration under your account.
                </div>
            ) : (
                <form onSubmit={submit}>
                    <div className="mt-form-grid">
                        <div className="mt-field">
                            <label htmlFor="mt-site_id">
                                NACPASI Site <span className="mt-required">*</span>
                            </label>
                            <select
                                id="mt-site_id"
                                value={form.data.site_id}
                                onChange={(event) => form.setData('site_id', event.target.value)}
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
                                <small className="mt-error">{form.errors.site_id}</small>
                            )}
                        </div>

                        <Field
                            label="Router Name"
                            name="name"
                            value={form.data.name}
                            onChange={(value) => form.setData('name', value)}
                            error={form.errors.name}
                            required
                            placeholder="NACPASI Main Router"
                        />

                        <Field
                            label="Router Model"
                            name="model"
                            value={form.data.model}
                            onChange={(value) => form.setData('model', value)}
                            error={form.errors.model}
                            required
                            placeholder="hEX S E60iUGS"
                        />

                        <Field
                            label="Router MAC Address"
                            name="mac_address"
                            value={form.data.mac_address}
                            onChange={(value) => form.setData('mac_address', value)}
                            error={form.errors.mac_address}
                            placeholder="AA:BB:CC:DD:EE:FF"
                            help="Optional. Use the router MAC address if known."
                        />

                        <Field
                            label="Serial Number"
                            name="serial_number"
                            value={form.data.serial_number}
                            onChange={(value) => form.setData('serial_number', value)}
                            error={form.errors.serial_number}
                            placeholder="Optional serial number"
                        />
                    </div>

                    <div className="mt-form-footer">
                        <p>
                            The generated token is displayed once after registration.
                            Store it securely for the router setup stage.
                        </p>

                        <button className="mt-primary-button" disabled={form.processing}>
                            {form.processing ? 'Registering router…' : 'Register MikroTik Router'}
                        </button>
                    </div>
                </form>
            )}
        </section>
    );
}


function formatBytes(value) {
    const bytes = Number(value || 0);

    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;

    return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`;
}

function SessionStatus({ value }) {
    const status = String(value || 'unknown').toLowerCase();

    return (
        <span className={`mt-data-status mt-data-status-${status}`}>
            {status.replaceAll('_', ' ')}
        </span>
    );
}

function Metric({ label, value, detail }) {
    return (
        <article className="mt-metric">
            <span>{label}</span>
            <strong>{value ?? 0}</strong>
            {detail && <small>{detail}</small>}
        </article>
    );
}

function OverviewTab({ integration }) {
    const device = integration.router || {};
    const commands = integration.commands || {};
    const sessions = integration.session_counts || {};

    return (
        <div className="mt-dashboard-content">
            <div className="mt-metrics-grid">
                <Metric label="Total sessions" value={sessions.total} detail="Sessions linked to this router" />
                <Metric label="Active clients" value={sessions.active} detail="Currently active in NACPASI" />
                <Metric label="Pending commands" value={commands.pending} detail="Waiting for router polling" />
                <Metric label="Successful commands" value={commands.succeeded} detail="Acknowledged by router" />
            </div>

            <section className="mt-dashboard-panel">
                <div className="mt-section-title">
                    <div>
                        <h3>Router information</h3>
                        <p>Latest information reported by the MikroTik integration.</p>
                    </div>
                    <Status value={device.status || integration.status} />
                </div>

                <div className="mt-details">
                    <div><span>Router name</span><strong>{device.name || integration.name || 'Not recorded'}</strong></div>
                    <div><span>Model</span><strong>{device.model || 'Not recorded'}</strong></div>
                    <div><span>MAC address</span><strong>{device.mac_address || 'Not recorded'}</strong></div>
                    <div><span>IP address</span><strong>{device.ip_address || 'Not reported'}</strong></div>
                    <div><span>Serial number</span><strong>{device.serial_number || 'Not recorded'}</strong></div>
                    <div><span>RouterOS / Firmware</span><strong>{device.firmware_version || 'Not reported'}</strong></div>
                    <div><span>Organization</span><strong>{integration.organization || '—'}</strong></div>
                    <div><span>Site</span><strong>{integration.site || '—'}</strong></div>
                    <div><span>Last heartbeat</span><strong>{formatDate(device.last_seen_at)}</strong></div>
                    <div><span>Last server connection</span><strong>{formatDate(integration.last_connected_at)}</strong></div>
                </div>

                {integration.last_error && (
                    <div className="mt-router-error">
                        <strong>Latest integration error</strong>
                        <p>{integration.last_error}</p>
                    </div>
                )}
            </section>

            <section className="mt-dashboard-panel">
                <div className="mt-section-title">
                    <div>
                        <h3>Command queue</h3>
                        <p>Commands are processed when the router polls NACPASI.</p>
                    </div>
                </div>

                <div className="mt-command-summary">
                    <div><span>Pending</span><strong>{commands.pending ?? 0}</strong></div>
                    <div><span>Processing</span><strong>{commands.processing ?? 0}</strong></div>
                    <div><span>Succeeded</span><strong>{commands.succeeded ?? 0}</strong></div>
                    <div><span>Failed</span><strong>{commands.failed ?? 0}</strong></div>
                </div>
            </section>
        </div>
    );
}

function SessionsTab({ integration, canManageDevices }) {
    const [disconnectingId, setDisconnectingId] = useState(null);
    const sessions = integration.sessions || [];

    const disconnect = (session) => {
        if (!window.confirm(`Queue a disconnect for ${session.client_mac}? The router must acknowledge the command before the session is marked disconnected.`)) {
            return;
        }

        setDisconnectingId(session.id);

        router.post(
            `/network-connections/mikrotik/${integration.id}/sessions/${session.id}/disconnect`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setDisconnectingId(null),
                onSuccess: () => router.reload({
                    only: ['integrations'],
                    preserveScroll: true,
                }),
            }
        );
    };

    return (
        <div className="mt-dashboard-content">
            <div className="mt-section-title">
                <div>
                    <h3>Client sessions</h3>
                    <p>Latest {sessions.length} sessions associated with this router.</p>
                </div>
                <span className="mt-count-label">{integration.session_counts?.active ?? 0} active</span>
            </div>

            {sessions.length === 0 ? (
                <div className="mt-empty">
                    <h3>No sessions recorded</h3>
                    <p>Sessions linked to this router will appear here after authorization.</p>
                </div>
            ) : (
                <div className="mt-table-wrap">
                    <table className="mt-data-table">
                        <thead>
                            <tr>
                                <th>Client</th>
                                <th>Customer</th>
                                <th>Package</th>
                                <th>Status</th>
                                <th>Expires</th>
                                <th>Traffic</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {sessions.map((session) => {
                                const active = session.status === 'active' && !session.ended_at;

                                return (
                                    <tr key={session.id}>
                                        <td>
                                            <strong>{session.client_mac || 'Unknown MAC'}</strong>
                                            <small>{session.client_ip || 'No IP reported'}</small>
                                            <small>Started: {formatDate(session.started_at)}</small>
                                        </td>
                                        <td>
                                            <strong>{session.customer?.name || 'Guest'}</strong>
                                            <small>{session.customer?.phone || 'No phone'}</small>
                                        </td>
                                        <td>
                                            <strong>{session.subscription?.package_name || '—'}</strong>
                                            <small>{session.subscription?.reference || ''}</small>
                                        </td>
                                        <td><SessionStatus value={session.status} /></td>
                                        <td>{formatDate(session.expires_at || session.subscription?.expires_at)}</td>
                                        <td>
                                            <small>↓ {formatBytes(session.bytes_in)}</small>
                                            <small>↑ {formatBytes(session.bytes_out)}</small>
                                        </td>
                                        <td>
                                            {active && canManageDevices ? (
                                                <button
                                                    type="button"
                                                    className="mt-danger-button"
                                                    disabled={disconnectingId === session.id}
                                                    onClick={() => disconnect(session)}
                                                >
                                                    {disconnectingId === session.id ? 'Queuing…' : 'Disconnect'}
                                                </button>
                                            ) : (
                                                <span className="mt-muted">—</span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            <p className="mt-table-note">
                A disconnect request is not a confirmed disconnection. The session changes
                state after the MikroTik router acknowledges the command.
            </p>
        </div>
    );
}

function CommandsTab({ integration }) {
    const commands = integration.recent_commands || [];

    return (
        <div className="mt-dashboard-content">
            <div className="mt-section-title">
                <div>
                    <h3>Recent router commands</h3>
                    <p>Latest {commands.length} commands for this integration.</p>
                </div>
            </div>

            {commands.length === 0 ? (
                <div className="mt-empty">
                    <h3>No commands yet</h3>
                    <p>Authorization and disconnect commands will be listed here.</p>
                </div>
            ) : (
                <div className="mt-table-wrap">
                    <table className="mt-data-table">
                        <thead>
                            <tr>
                                <th>Command</th>
                                <th>Target MAC</th>
                                <th>Status</th>
                                <th>Attempts</th>
                                <th>Created</th>
                                <th>Executed</th>
                            </tr>
                        </thead>
                        <tbody>
                            {commands.map((command) => (
                                <tr key={command.id}>
                                    <td>
                                        <strong>{String(command.type || '').replaceAll('_', ' ')}</strong>
                                        <small>#{command.id} · {command.uuid || 'No UUID'}</small>
                                        {command.error_message && (
                                            <small className="mt-command-error">{command.error_message}</small>
                                        )}
                                    </td>
                                    <td>{command.target_mac || command.session?.client_mac || '—'}</td>
                                    <td><SessionStatus value={command.status} /></td>
                                    <td>{command.attempts}</td>
                                    <td>{formatDate(command.created_at)}</td>
                                    <td>{formatDate(command.executed_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <p className="mt-table-note">
                Pending commands wait for the router to poll the server. A command is
                successful only after a valid acknowledgement is received.
            </p>
        </div>
    );
}

function SetupTab({ integration, token, canManageDevices }) {
    return (
        <div className="mt-dashboard-content">
            <section className="mt-dashboard-panel">
                <div className="mt-section-title">
                    <div>
                        <h3>Router connection setup</h3>
                        <p>Connection details and deployment requirements.</p>
                    </div>
                </div>

                <ol className="mt-setup-steps">
                    <li><strong>Register the router</strong><span>Use the registration form to create a router integration for the correct NACPASI site.</span></li>
                    <li><strong>Store the one-time credential</strong><span>The registration token is shown once. Keep it in a secure location and do not share it publicly.</span></li>
                    <li><strong>Configure the router agent</strong><span>The router-side agent must use the NACPASI HTTPS API, authenticate with its assigned credential, send heartbeats, poll commands and acknowledge command results.</span></li>
                    <li><strong>Verify the heartbeat</strong><span>When the server receives a valid heartbeat, the integration and router device status can update.</span></li>
                </ol>

                {canManageDevices && integration?.id && (
                    <div className="mt-setup-token">
                        <strong>Router API token</strong>
                        <p>
                            Generate a replacement token if the router no longer has its
                            current credential. The previous token will stop working.
                        </p>
                        <button
                            type="button"
                            className="mt-primary-button"
                            onClick={() => {
                                const confirmed = window.confirm(
                                    'Regenerate this router token? The current token will stop working immediately.'
                                );

                                if (!confirmed) return;

                                router.post(
                                    `/network-connections/mikrotik/${integration.id}/token`,
                                    {},
                                    { preserveScroll: true }
                                );
                            }}
                        >
                            Regenerate router token
                        </button>
                    </div>
                )}


                {token && canManageDevices && (
                    <div className="mt-setup-token">
                        <strong>One-time token from the latest registration</strong>
                        <p>This token is only available in the current page response. Copy it before leaving or refreshing.</p>
                    </div>
                )}

                <div className="mt-setup-warning">
                    <strong>Important</strong>
                    <p>
                        This dashboard does not yet provide a verified RouterOS installation
                        script. Do not paste unverified commands into the router. The router
                        should initiate outbound HTTPS connections; do not open inbound
                        management ports to the public internet for this integration.
                    </p>
                </div>
            </section>
        </div>
    );
}

export default function MikroTik({ integrations = [], availableSites = [], canManageDevices = false }) {
    const { flash = {} } = usePage().props;
    const [copied, setCopied] = useState(false);
    const [copyError, setCopyError] = useState('');
    const [selectedId, setSelectedId] = useState(integrations[0]?.id ?? '');

    const token = flash.mikrotik_router_token || null;
    const selectedIntegration = integrations.find(
        (item) => String(item.id) === String(selectedId)
    ) || integrations[0] || null;

    const [activeTab, setActiveTab] = useState('overview');

    const copyToken = async () => {
        if (!token) return;

        try {
            await navigator.clipboard.writeText(token);
            setCopied(true);
            setCopyError('');
        } catch {
            setCopied(false);
            setCopyError('Copy failed. Select the token and copy it manually.');
        }
    };

    const refresh = () => router.reload({
        only: ['integrations'],
        preserveScroll: true,
    });

    const tabs = [
        { id: 'overview', label: 'Overview' },
        { id: 'sessions', label: 'Clients & Sessions' },
        { id: 'commands', label: 'Commands' },
        { id: 'setup', label: 'Router Setup' },
    ];

    return (
        <AuthenticatedLayout>
            <Head title="MikroTik Management" />

            <main className="mt-page">
                <div className="mt-breadcrumb">
                    <Link href="/dashboard">Dashboard</Link>
                    <span>/</span>
                    <Link href="/network-connections">Network Connections</Link>
                    <span>/</span>
                    <strong>MikroTik Management</strong>
                </div>

                <header className="mt-page-heading">
                    <div>
                        <span className="mt-eyebrow">NETWORK MANAGEMENT</span>
                        <h1>MikroTik Management</h1>
                        <p>Monitor routers, manage client sessions and inspect network commands.</p>
                    </div>
                    <div className="mt-heading-icon">⌁</div>
                </header>

                {flash.success && <div className="mt-alert mt-alert-success" role="status">{flash.success}</div>}
                {flash.error && <div className="mt-alert mt-alert-error" role="alert">{flash.error}</div>}

                {token && (
                    <section className="mt-token-panel">
                        <div>
                            <span className="mt-eyebrow">ONE-TIME ROUTER CREDENTIAL</span>
                            <h2>Router API token ready</h2>
                            <p>
                                Copy this token and configure it on the MikroTik router.
                                It will not be shown again after you leave or refresh this page.
                            </p>
                        </div>
                        <textarea
                            className="mt-token"
                            value={token}
                            readOnly
                            rows={2}
                            onFocus={(event) => event.target.select()}
                            aria-label="One-time MikroTik router token"
                        />
                        <div className="mt-token-actions">
                            <button type="button" className="mt-primary-button" onClick={copyToken}>
                                {copied ? 'Copied' : 'Copy router token'}
                            </button>
                            {copyError && <span className="mt-error">{copyError}</span>}
                        </div>
                    </section>
                )}

                {canManageDevices && <RegistrationForm sites={availableSites} />}

                <section className="mt-list-section">
                    <div className="mt-list-heading">
                        <div>
                            <span className="mt-eyebrow">DEVICE MANAGEMENT</span>
                            <h2>Router Dashboard</h2>
                            <p>{integrations.length} registered MikroTik integration(s)</p>
                        </div>
                        <button type="button" className="mt-refresh-button" onClick={refresh}>
                            ↻ Refresh data
                        </button>
                    </div>

                    {integrations.length > 0 ? (
                        <>
                            <div className="mt-router-selector">
                                <label htmlFor="mt-router-select">Selected router</label>
                                <select
                                    id="mt-router-select"
                                    value={selectedIntegration?.id ?? ''}
                                    onChange={(event) => {
                                        setSelectedId(event.target.value);
                                        setActiveTab('overview');
                                    }}
                                >
                                    {integrations.map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.router?.name || item.name} — {item.site || 'Unknown site'}
                                        </option>
                                    ))}
                                </select>
                                {selectedIntegration && (
                                    <Status value={selectedIntegration.router?.status || selectedIntegration.status} />
                                )}
                            </div>

                            {selectedIntegration && (
                                <section className="mt-dashboard">
                                    <nav className="mt-dashboard-tabs" aria-label="MikroTik dashboard sections">
                                        {tabs.map((tab) => (
                                            <button
                                                type="button"
                                                key={tab.id}
                                                className={activeTab === tab.id ? 'active' : ''}
                                                aria-current={activeTab === tab.id ? 'page' : undefined}
                                                onClick={() => setActiveTab(tab.id)}
                                            >
                                                {tab.label}
                                            </button>
                                        ))}
                                    </nav>

                                    {activeTab === 'overview' && <OverviewTab integration={selectedIntegration} />}
                                    {activeTab === 'sessions' && (
                                        <SessionsTab
                                            integration={selectedIntegration}
                                            canManageDevices={canManageDevices}
                                        />
                                    )}
                                    {activeTab === 'commands' && <CommandsTab integration={selectedIntegration} />}
                                    {activeTab === 'setup' && (
                                        <SetupTab
                                            integration={selectedIntegration}
                                            token={token}
                                            canManageDevices={canManageDevices}
                                        />
                                    )}
                                </section>
                            )}
                        </>
                    ) : (
                        <>
                            <section className="mt-dashboard">
                                <nav
                                    className="mt-dashboard-tabs"
                                    aria-label="MikroTik setup sections"
                                >
                                    <button
                                        type="button"
                                        className="active"
                                        aria-current="page"
                                    >
                                        Router Setup
                                    </button>
                                </nav>

                                <SetupTab
                                    integration={null}
                                    token={token}
                                    canManageDevices={canManageDevices}
                                />
                            </section>

                            <div className="mt-empty">
                                <div>⌁</div>
                                <h3>No MikroTik routers registered</h3>
                                <p>
                                    Register a router using the form above.
                                    It will appear in this dashboard after registration.
                                </p>
                            </div>
                        </>
                    )}
                </section>

                <div className="mt-note">
                    <strong>Connection model</strong>
                    <p>
                        MikroTik routers initiate secure HTTPS communication with NACPASI.
                        A router is considered connected only after the server receives a
                        valid heartbeat. A queued command is not treated as completed until
                        the router acknowledges it.
                    </p>
                </div>
            </main>
        </AuthenticatedLayout>
    );
}
