import './NetworkRecords.css';

import { router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';

const MINUTE_MS = 60 * 1000;

function expiryState(session, now) {
    const status = String(session.status || 'unknown').toLowerCase();

    if (status === 'disconnected') return 'disconnected';
    if (status === 'expired') return 'expired';

    if (!session.expires_at) return status === 'active' ? 'active' : status;

    const expiry = new Date(session.expires_at).getTime();
    if (!Number.isFinite(expiry)) return status === 'active' ? 'active' : status;
    if (expiry <= now) return 'expired';

    if (status !== 'active') return status;

    const remaining = expiry - now;
    if (remaining <= 5 * MINUTE_MS) return 'critical';
    if (remaining <= 30 * MINUTE_MS) return 'expiring';

    return 'active';
}

function expiryCountdown(session, now) {
    if (String(session.status || '').toLowerCase() === 'disconnected') {
        return 'Disconnected';
    }

    if (!session.expires_at) return 'No expiry';

    const expiry = new Date(session.expires_at).getTime();
    if (!Number.isFinite(expiry)) return 'Unknown';

    const total = Math.max(0, Math.floor((expiry - now) / 1000));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = total % 60;

    return [hours, minutes, seconds]
        .map((part) => String(part).padStart(2, '0'))
        .join(':');
}

function LiveExpiryMonitor({ sessions = [] }) {
    const [now, setNow] = useState(() => Date.now());
    const [filter, setFilter] = useState('all');
    const [search, setSearch] = useState('');

    useEffect(() => {
        const tick = window.setInterval(() => setNow(Date.now()), 1000);
        const refresh = window.setInterval(() => {
            router.reload({
                only: ['records'],
                preserveState: true,
                preserveScroll: true,
            });
        }, 20000);

        return () => {
            window.clearInterval(tick);
            window.clearInterval(refresh);
        };
    }, []);

    const classified = useMemo(
        () => sessions.map((session) => ({
            ...session,
            monitor_state: expiryState(session, now),
        })),
        [sessions, now]
    );

    const counts = useMemo(() => ({
        all: classified.length,
        active: classified.filter((item) => item.monitor_state === 'active').length,
        expiring: classified.filter((item) => item.monitor_state === 'expiring').length,
        critical: classified.filter((item) => item.monitor_state === 'critical').length,
        expired: classified.filter((item) => item.monitor_state === 'expired').length,
    }), [classified]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        return classified.filter((session) => {
            const matchesState = filter === 'all'
                || session.monitor_state === filter;
            const searchable = [
                session.customer_name,
                session.customer_phone,
                session.client_mac,
                session.client_ip,
                session.site,
                session.package_name,
                session.subscription_id,
            ].filter(Boolean).join(' ').toLowerCase();

            return matchesState && (!term || searchable.includes(term));
        });
    }, [classified, filter, search]);

    const options = [
        ['all', 'All'],
        ['active', 'Active'],
        ['expiring', 'Expiring Soon'],
        ['critical', 'Critical'],
        ['expired', 'Expired'],
    ];

    return (
        <section className="ncr-expiry-monitor">
            <div className="ncr-expiry-heading">
                <div>
                    <span className="ncr-eyebrow">LIVE SESSION TRACKING</span>
                    <h3>WiFi Session Expiry Monitor</h3>
                    <p>Countdown updates every second; records refresh from the server every 20 seconds.</p>
                </div>
                <span className="ncr-live-indicator"><span /> LIVE</span>
            </div>

            <div className="ncr-expiry-summary">
                {[
                    ['All Sessions', counts.all, 'all'],
                    ['Active', counts.active, 'active'],
                    ['Expiring Soon', counts.expiring, 'expiring'],
                    ['Critical', counts.critical, 'critical'],
                    ['Expired', counts.expired, 'expired'],
                ].map(([label, value, key]) => (
                    <button
                        type="button"
                        key={key}
                        className={`ncr-expiry-stat ncr-expiry-stat-${key} ${filter === key ? 'selected' : ''}`}
                        onClick={() => setFilter(key)}
                    >
                        <span>{label}</span>
                        <strong>{value}</strong>
                    </button>
                ))}
            </div>

            <div className="ncr-expiry-controls">
                <div className="ncr-expiry-filters">
                    {options.map(([value, label]) => (
                        <button
                            type="button"
                            key={value}
                            className={filter === value ? 'selected' : ''}
                            onClick={() => setFilter(value)}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <input
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Search customer, phone, MAC, IP, site..."
                    aria-label="Search WiFi sessions"
                />
            </div>

            {filtered.length === 0 ? (
                <div className="ncr-expiry-empty">
                    No sessions match the selected filter or search.
                </div>
            ) : (
                <div className="ncr-expiry-list">
                    {filtered.map((session) => {
                        const state = session.monitor_state;
                        const expired = state === 'expired';
                        const disconnected = state === 'disconnected';

                        return (
                            <article className={`ncr-expiry-card ncr-expiry-card-${state}`} key={session.id}>
                                <div className="ncr-expiry-card-main">
                                    <div className="ncr-expiry-customer">
                                        <strong>{session.customer_name || 'Customer not linked'}</strong>
                                        <span>{session.customer_phone || 'No phone recorded'}</span>
                                    </div>
                                    <span className={`ncr-status ncr-status-${state}`}>
                                        {state === 'expiring' ? 'Expiring Soon' : state.replaceAll('_', ' ')}
                                    </span>
                                </div>

                                <div className="ncr-expiry-details">
                                    <div><span>Package</span><strong>{session.package_name || '—'}</strong></div>
                                    <div><span>Site</span><strong>{session.site || '—'}</strong></div>
                                    <div><span>Client MAC</span><strong className="ncr-mono">{session.client_mac || '—'}</strong></div>
                                    <div><span>Client IP</span><strong className="ncr-mono">{session.client_ip || '—'}</strong></div>
                                    <div><span>Started</span><strong>{date(session.started_at)}</strong></div>
                                    <div><span>Expires At</span><strong>{date(session.expires_at)}</strong></div>
                                </div>

                                <div className="ncr-expiry-card-footer">
                                    <div>
                                        <span>TIME REMAINING</span>
                                        <strong className="ncr-countdown">
                                            {expired ? '00:00:00' : expiryCountdown(session, now)}
                                        </strong>
                                    </div>
                                    <div className="ncr-expiry-actions">
                                        {expired && !disconnected && (
                                            <small>Expired in NACPASI. Omada disconnect is not verified. Open Omada separately to check the client.</small>
                                        )}
                                        {disconnected && (
                                            <small>Session marked disconnected in NACPASI.</small>
                                        )}
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}
        </section>
    );
}


function date(value) {
    if (!value) return '—';

    const parsed = new Date(value);

    return Number.isNaN(parsed.getTime())
        ? '—'
        : parsed.toLocaleString();
}

function Status({ value }) {
    const status = String(value || 'unknown').toLowerCase();

    return (
        <span className={`ncr-status ncr-status-${status}`}>
            {status.replaceAll('_', ' ')}
        </span>
    );
}

function Section({ title, description, count, children, empty }) {
    return (
        <section className="ncr-section">
            <div className="ncr-heading">
                <div>
                    <h3>{title}</h3>
                    <p>{description}</p>
                </div>
                <span className="ncr-count">{count} total</span>
            </div>

            {empty ? (
                <div className="ncr-empty">
                    <span>▤</span>
                    <strong>No records available</strong>
                    <p>Records zitaonekana hapa baada ya mfumo kuzihifadhi.</p>
                </div>
            ) : (
                <div className="ncr-table-wrap">
                    {children}
                </div>
            )}
        </section>
    );
}

export default function NetworkRecords({ records = {} }) {
    const counts = records.counts || {};

    const integrations = records.integrations || [];
    const credentials = records.credentials || [];
    const commands = records.commands || [];
    const sessions = records.sessions || [];
    const logs = records.logs || [];

    return (
        <div className="ncr-container">
            <div className="ncr-title">
                <div>
                    <span className="ncr-eyebrow">DATABASE MONITOR</span>
                    <h2>Network Database Records</h2>
                    <p>
                        View stored network integration, credential,
                        command, session and event records.
                    </p>
                </div>
            </div>

            <div className="ncr-summary">
                {[
                    ['Integrations', counts.integrations ?? 0],
                    ['Credentials', counts.credentials ?? 0],
                    ['Commands', counts.commands ?? 0],
                    ['WiFi Sessions', counts.sessions ?? 0],
                    ['Network Logs', counts.logs ?? 0],
                ].map(([label, value]) => (
                    <div className="ncr-summary-card" key={label}>
                        <span>{label}</span>
                        <strong>{value}</strong>
                    </div>
                ))}
            </div>

            <Section
                title="Network Integrations"
                description="Registered external network controllers."
                count={counts.integrations || 0}
                empty={integrations.length === 0}
            >
                <table>
                    <thead>
                        <tr>
                            <th>Controller</th>
                            <th>Provider</th>
                            <th>Site</th>
                            <th>API URL</th>
                            <th>Version</th>
                            <th>Controller Site ID</th>
                            <th>Status</th>
                            <th>Last Authentication</th>
                        </tr>
                    </thead>
                    <tbody>
                        {integrations.map((item) => (
                            <tr key={item.id}>
                                <td>
                                    <strong>{item.name}</strong>
                                    <small>Record #{item.id}</small>
                                </td>
                                <td>{item.provider}</td>
                                <td>{item.site?.name || '—'}</td>
                                <td className="ncr-url">{item.controller_url || '—'}</td>
                                <td>{item.controller_version || '—'}</td>
                                <td>{item.controller_site_id || 'Not mapped'}</td>
                                <td><Status value={item.status} /></td>
                                <td>{date(item.last_connected_at)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            <Section
                title="Network Credentials"
                description="Credential metadata only. Passwords and encrypted secrets are never displayed."
                count={counts.credentials || 0}
                empty={credentials.length === 0}
            >
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Provider</th>
                            <th>Credential Type</th>
                            <th>Username</th>
                            <th>Site</th>
                            <th>Device ID</th>
                            <th>Status</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        {credentials.map((item) => (
                            <tr key={item.id}>
                                <td>#{item.id}</td>
                                <td>{item.provider}</td>
                                <td>{item.credential_type}</td>
                                <td>{item.username || '—'}</td>
                                <td>{item.site || '—'}</td>
                                <td>{item.device_id ?? '—'}</td>
                                <td><Status value={item.status} /></td>
                                <td>{date(item.created_at)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            <Section
                title="Network Commands"
                description="Remote network commands and their execution states."
                count={counts.commands || 0}
                empty={commands.length === 0}
            >
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Command UUID</th>
                            <th>Command Type</th>
                            <th>Target MAC</th>
                            <th>Integration</th>
                            <th>Site</th>
                            <th>Attempts</th>
                            <th>Status</th>
                            <th>Last Attempt</th>
                            <th>Executed</th>
                        </tr>
                    </thead>
                    <tbody>
                        {commands.map((item) => (
                            <tr key={item.id}>
                                <td>#{item.id}</td>
                                <td className="ncr-mono">
                                    {item.command_uuid || '—'}
                                </td>
                                <td>{item.command_type}</td>
                                <td className="ncr-mono">{item.target_mac || '—'}</td>
                                <td>{item.integration || '—'}</td>
                                <td>{item.site || '—'}</td>
                                <td>{item.attempts}</td>
                                <td><Status value={item.status} /></td>
                                <td>{date(item.last_attempt_at)}</td>
                                <td>{date(item.executed_at)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            <LiveExpiryMonitor sessions={sessions} />

            <Section
                title="WiFi Sessions"
                description="Client connection sessions recorded by NACPASI."
                count={counts.sessions || 0}
                empty={sessions.length === 0}
            >
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Site</th>
                            <th>Client MAC</th>
                            <th>Client IP</th>
                            <th>Subscription ID</th>
                            <th>Device ID</th>
                            <th>Status</th>
                            <th>Expiry / Access Note</th>
                            <th>Started</th>
                            <th>Expires</th>
                            <th>Ended</th>
                            <th>Bytes In</th>
                            <th>Bytes Out</th>
                        </tr>
                    </thead>
                    <tbody>
                        {sessions.map((item) => (
                            <tr key={item.id}>
                                <td>#{item.id}</td>
                                <td>{item.site || '—'}</td>
                                <td className="ncr-mono">{item.client_mac || '—'}</td>
                                <td className="ncr-mono">{item.client_ip || '—'}</td>
                                <td>{item.subscription_id ?? '—'}</td>
                                <td>{item.device_id ?? '—'}</td>
                                <td><Status value={item.status} /></td>
                                <td>{item.expiry_note || '—'}</td>
                                <td>{date(item.started_at)}</td>
                                <td>{date(item.expires_at)}</td>
                                <td>{date(item.ended_at)}</td>
                                <td>{item.bytes_in ?? 0}</td>
                                <td>{item.bytes_out ?? 0}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            <Section
                title="Network Logs"
                description="Recorded network events, warnings and errors."
                count={counts.logs || 0}
                empty={logs.length === 0}
            >
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Level</th>
                            <th>Event</th>
                            <th>Message</th>
                            <th>Site</th>
                            <th>Device ID</th>
                            <th>Occurred At</th>
                        </tr>
                    </thead>
                    <tbody>
                        {logs.map((item) => (
                            <tr key={item.id}>
                                <td>#{item.id}</td>
                                <td><Status value={item.level} /></td>
                                <td>{item.event}</td>
                                <td className="ncr-message">{item.message || '—'}</td>
                                <td>{item.site || '—'}</td>
                                <td>{item.device_id ?? '—'}</td>
                                <td>{date(item.occurred_at)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Section>

            <div className="ncr-security-note">
                <strong>Data protection</strong>
                <p>
                    Passwords, encrypted credential secrets, API tokens,
                    raw command payloads, raw API responses and log context
                    JSON are not exposed by this viewer.
                </p>
            </div>
        </div>
    );
}
