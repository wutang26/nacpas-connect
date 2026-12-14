import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';

const styles = {
    page: { padding: '24px', maxWidth: '1500px', margin: '0 auto' },
    header: {
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'center',
        flexWrap: 'wrap',
        gap: '16px',
        marginBottom: '24px',
    },
    title: { margin: 0, color: '#123d2b', fontSize: '26px', fontWeight: 800 },
    subtitle: { margin: '7px 0 0', color: '#64748b', fontSize: '14px', lineHeight: 1.6 },
    link: { color: '#218653', textDecoration: 'none', fontWeight: 700, fontSize: '13px' },
    cards: {
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))',
        gap: '14px',
        marginBottom: '22px',
    },
    card: {
        background: '#fff',
        border: '1px solid #e2e8f0',
        borderRadius: '13px',
        padding: '18px',
        minWidth: 0,
    },
    cardLabel: { color: '#64748b', fontSize: '12px', marginBottom: '9px' },
    cardValue: { color: '#123d2b', fontSize: '27px', fontWeight: 800 },
    panel: {
        background: '#fff',
        border: '1px solid #e2e8f0',
        borderRadius: '13px',
        overflow: 'hidden',
        marginBottom: '20px',
    },
    panelHeader: {
        padding: '17px 20px',
        borderBottom: '1px solid #e2e8f0',
        color: '#123d2b',
        fontWeight: 800,
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'center',
        flexWrap: 'wrap',
        gap: '10px',
    },
    router: { padding: '20px', borderBottom: '1px solid #e2e8f0' },
    routerHeader: {
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'flex-start',
        flexWrap: 'wrap',
        gap: '12px',
        marginBottom: '17px',
    },
    routerName: { color: '#123d2b', fontSize: '17px', fontWeight: 800 },
    muted: { color: '#64748b', fontSize: '12px', marginTop: '5px', lineHeight: 1.6 },
    details: {
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))',
        gap: '10px',
        marginBottom: '17px',
    },
    detail: { background: '#f8fafc', borderRadius: '9px', padding: '12px' },
    detailLabel: { color: '#64748b', fontSize: '11px', marginBottom: '6px' },
    detailValue: { color: '#1e293b', fontSize: '13px', fontWeight: 700, overflowWrap: 'anywhere' },
    queue: {
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(115px, 1fr))',
        gap: '9px',
        marginBottom: '17px',
    },
    queueItem: { border: '1px solid #e2e8f0', borderRadius: '9px', padding: '11px' },
    queueLabel: { color: '#64748b', fontSize: '11px', marginBottom: '5px' },
    queueValue: { color: '#123d2b', fontWeight: 800, fontSize: '20px' },
    sectionTitle: { color: '#123d2b', fontWeight: 800, fontSize: '13px', margin: '18px 0 10px' },
    tableWrap: { overflowX: 'auto' },
    table: { width: '100%', borderCollapse: 'collapse', minWidth: '760px' },
    th: {
        textAlign: 'left',
        padding: '12px 14px',
        background: '#f8fafc',
        color: '#64748b',
        fontSize: '11px',
        textTransform: 'uppercase',
        letterSpacing: '.04em',
        whiteSpace: 'nowrap',
    },
    td: {
        padding: '13px 14px',
        borderTop: '1px solid #f1f5f9',
        color: '#334155',
        fontSize: '12px',
        verticalAlign: 'top',
    },
    empty: { padding: '35px 20px', textAlign: 'center', color: '#64748b', fontSize: '13px' },
    small: { fontSize: '11px', color: '#64748b', marginTop: '4px', lineHeight: 1.5 },
    footer: { color: '#64748b', fontSize: '12px', lineHeight: 1.7, marginTop: '10px' },
};

function Status({ fresh }) {
    return (
        <span style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: '6px',
            padding: '6px 10px',
            borderRadius: '20px',
            background: fresh ? '#dcfce7' : '#fef3c7',
            color: fresh ? '#166534' : '#92400e',
            fontSize: '11px',
            fontWeight: 800,
            whiteSpace: 'nowrap',
        }}>
            ● {fresh ? 'AGENT ONLINE' : 'NO FRESH HEARTBEAT'}
        </span>
    );
}

function CommandStatus({ status }) {
    const colors = {
        pending: ['#fef3c7', '#92400e'],
        processing: ['#dbeafe', '#1d4ed8'],
        succeeded: ['#dcfce7', '#166534'],
        failed: ['#fee2e2', '#991b1b'],
        unknown: ['#f1f5f9', '#475569'],
    };

    const [background, color] = colors[status] || colors.unknown;

    return (
        <span style={{
            display: 'inline-block',
            padding: '5px 9px',
            borderRadius: '20px',
            background,
            color,
            fontSize: '10px',
            fontWeight: 800,
            textTransform: 'uppercase',
            whiteSpace: 'nowrap',
        }}>
            {status || 'unknown'}
        </span>
    );
}

function formatDate(value) {
    if (!value) return 'Haijaripotiwa';

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) return 'Tarehe haijulikani';

    return date.toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

function responseText(response) {
    if (response === null || response === undefined || response === '') {
        return 'Hakuna ACK response';
    }

    if (typeof response === 'string') return response;

    try {
        return JSON.stringify(response, null, 2);
    } catch {
        return 'Response haijaweza kusomwa';
    }
}

function Detail({ label, value }) {
    return (
        <div style={styles.detail}>
            <div style={styles.detailLabel}>{label}</div>
            <div style={styles.detailValue}>{value || '—'}</div>
        </div>
    );
}

function QueueItem({ label, value }) {
    return (
        <div style={styles.queueItem}>
            <div style={styles.queueLabel}>{label}</div>
            <div style={styles.queueValue}>{value ?? 0}</div>
        </div>
    );
}

function RouterCard({ router }) {
    const device = router.router || {};
    const commands = router.commands || {};
    const recentCommands = Array.isArray(router.recent_commands)
        ? router.recent_commands
        : [];

    return (
        <div style={styles.router}>
            <div style={styles.routerHeader}>
                <div>
                    <div style={styles.routerName}>
                        {router.router_name || device.name || 'MikroTik Router'}
                    </div>
                    <div style={styles.muted}>
                        Site: {router.site_name || 'Unknown'}
                        {' · '}
                        Integration: {router.integration_status || 'Unknown'}
                    </div>
                </div>
                <Status fresh={Boolean(router.telemetry_fresh)} />
            </div>

            <div style={styles.details}>
                <Detail label="Router Model" value={device.model || router.router_model} />
                <Detail label="RouterOS Version" value={device.firmware_version} />
                <Detail label="IP Address" value={device.ip_address} />
                <Detail label="MAC Address" value={device.mac_address} />
                <Detail label="Serial Number" value={device.serial_number} />
                <Detail label="Device Status" value={device.device_status} />
                <Detail label="Last Heartbeat" value={formatDate(router.reported_at)} />
                <Detail label="Last Device Seen" value={formatDate(device.last_seen_at)} />
            </div>

            <div style={styles.sectionTitle}>COMMAND QUEUE</div>

            <div style={styles.queue}>
                <QueueItem label="Pending" value={commands.pending} />
                <QueueItem label="Processing" value={commands.processing} />
                <QueueItem label="Succeeded" value={commands.succeeded} />
                <QueueItem label="Failed" value={commands.failed} />
                <QueueItem label="Unknown" value={commands.unknown} />
            </div>

            <div style={styles.details}>
                <Detail label="Hotspot Servers" value={router.hotspot_server_count ?? 0} />
                <Detail label="Active Router Users" value={
                    router.telemetry_fresh ? router.active_user_count ?? 0 : 'Data stale'
                } />
                <Detail label="Last Integration Connection" value={formatDate(router.last_connected_at)} />
            </div>

            {!router.telemetry_fresh && (
                <div style={{
                    background: '#fffbeb',
                    border: '1px solid #fde68a',
                    color: '#92400e',
                    padding: '12px',
                    borderRadius: '9px',
                    fontSize: '12px',
                    lineHeight: 1.6,
                    marginBottom: '14px',
                }}>
                    Hakuna heartbeat mpya ndani ya sekunde 90. Router imehesabiwa offline
                    kwa upande wa telemetry. Takwimu za sasa za Hotspot na active users
                    hazijathibitishwa.
                </div>
            )}

            {router.last_error && (
                <div style={{
                    background: '#fef2f2',
                    border: '1px solid #fecaca',
                    color: '#991b1b',
                    padding: '12px',
                    borderRadius: '9px',
                    fontSize: '12px',
                    marginBottom: '14px',
                    overflowWrap: 'anywhere',
                }}>
                    <strong>Integration error:</strong> {router.last_error}
                </div>
            )}

            <div style={styles.sectionTitle}>RECENT COMMAND ACTIVITY</div>

            {recentCommands.length === 0 ? (
                <div style={{
                    padding: '18px',
                    background: '#f8fafc',
                    borderRadius: '9px',
                    color: '#64748b',
                    fontSize: '12px',
                }}>
                    Hakuna command zilizorekodiwa kwa router hii.
                </div>
            ) : (
                <div style={styles.tableWrap}>
                    <table style={styles.table}>
                        <thead>
                            <tr>
                                <th style={styles.th}>Command</th>
                                <th style={styles.th}>Target MAC</th>
                                <th style={styles.th}>Status</th>
                                <th style={styles.th}>Attempts</th>
                                <th style={styles.th}>Created</th>
                                <th style={styles.th}>Executed</th>
                                <th style={styles.th}>Response / Error</th>
                            </tr>
                        </thead>
                        <tbody>
                            {recentCommands.map((command) => (
                                <tr key={command.id}>
                                    <td style={styles.td}>
                                        <strong>{command.type || '—'}</strong>
                                        <div style={styles.small}>ID: {command.id}</div>
                                        <div style={styles.small}>
                                            UUID: {command.uuid || '—'}
                                        </div>
                                    </td>
                                    <td style={styles.td}>{command.target_mac || '—'}</td>
                                    <td style={styles.td}>
                                        <CommandStatus status={command.status} />
                                    </td>
                                    <td style={styles.td}>{command.attempts ?? 0}</td>
                                    <td style={styles.td}>{formatDate(command.created_at)}</td>
                                    <td style={styles.td}>{formatDate(command.executed_at)}</td>
                                    <td style={styles.td}>
                                        {command.error_message ? (
                                            <div style={{
                                                color: '#991b1b',
                                                whiteSpace: 'pre-wrap',
                                                overflowWrap: 'anywhere',
                                            }}>
                                                {command.error_message}
                                            </div>
                                        ) : (
                                            <details>
                                                <summary style={{
                                                    cursor: 'pointer',
                                                    color: '#218653',
                                                    fontWeight: 700,
                                                }}>
                                                    View ACK response
                                                </summary>
                                                <pre style={{
                                                    whiteSpace: 'pre-wrap',
                                                    overflowWrap: 'anywhere',
                                                    fontSize: '11px',
                                                    background: '#f8fafc',
                                                    padding: '10px',
                                                    borderRadius: '7px',
                                                    maxWidth: '320px',
                                                }}>
                                                    {responseText(command.response)}
                                                </pre>
                                            </details>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

export default function RouterOsAgent({ routers = [], summary = {} }) {
    const safeRouters = Array.isArray(routers) ? routers : [];

    const metrics = [
        ['Registered Routers', summary.total_routers],
        ['Agents Online', summary.online_agents],
        ['Agents Offline', summary.offline_agents],
        ['Active Router Users', summary.active_users],
        ['Hotspot Servers', summary.hotspot_servers],
    ];

    return (
        <AuthenticatedLayout>
            <Head title="RouterOS Agent" />

            <div style={styles.page}>
                <div style={styles.header}>
                    <div>
                        <h1 style={styles.title}>RouterOS Agent</h1>
                        <p style={styles.subtitle}>
                            Central monitoring ya NACPASI RouterOS Agent, heartbeat,
                            command queue na majibu ya router.
                        </p>
                    </div>

                    <Link href="/network-integrations/mikrotik" style={styles.link}>
                        MikroTik Management →
                    </Link>
                </div>

                <div style={styles.cards}>
                    {metrics.map(([label, value]) => (
                        <div key={label} style={styles.card}>
                            <div style={styles.cardLabel}>{label}</div>
                            <div style={styles.cardValue}>{value ?? 0}</div>
                        </div>
                    ))}
                </div>

                <section style={styles.panel}>
                    <div style={styles.panelHeader}>
                        <span>Command Queue Overview</span>
                        <span style={{ color: '#64748b', fontSize: '11px', fontWeight: 500 }}>
                            All accessible routers
                        </span>
                    </div>

                    <div style={{ padding: '17px 20px' }}>
                        <div style={styles.queue}>
                            <QueueItem label="Pending" value={summary.pending_commands} />
                            <QueueItem label="Processing" value={summary.processing_commands} />
                            <QueueItem label="Succeeded" value={summary.succeeded_commands} />
                            <QueueItem label="Failed" value={summary.failed_commands} />
                            <QueueItem label="Unknown" value={summary.unknown_commands} />
                        </div>
                    </div>
                </section>

                <section style={styles.panel}>
                    <div style={styles.panelHeader}>
                        <span>Registered Router Agents</span>
                        <span style={{ color: '#64748b', fontSize: '12px', fontWeight: 500 }}>
                            {safeRouters.length} router(s)
                        </span>
                    </div>

                    {safeRouters.length === 0 ? (
                        <div style={styles.empty}>
                            <div style={{
                                fontSize: '30px',
                                marginBottom: '10px',
                            }}>
                                🤖
                            </div>
                            <strong style={{ color: '#123d2b' }}>
                                Hakuna MikroTik router iliyosajiliwa
                            </strong>
                            <p>
                                Hakuna router inayopatikana kwenye site unazoruhusiwa kuona.
                                Sajili integration kupitia MikroTik Management.
                            </p>
                            <Link href="/network-integrations/mikrotik" style={styles.link}>
                                Fungua MikroTik Management →
                            </Link>
                        </div>
                    ) : (
                        safeRouters.map((router) => (
                            <RouterCard key={router.id} router={router} />
                        ))
                    )}
                </section>

                <p style={styles.footer}>
                    Chanzo cha taarifa: MikroTik RouterOS heartbeat na Network Commands
                    zilizohifadhiwa Laravel. Agent huonekana online pale telemetry mpya
                    imepokelewa ndani ya sekunde 90. Ukurasa huu ni wa monitoring pekee;
                    hautumi commands wala kubadilisha configuration ya router.
                </p>
            </div>
        </AuthenticatedLayout>
    );
}
