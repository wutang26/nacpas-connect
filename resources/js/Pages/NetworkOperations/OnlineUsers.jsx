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
    title: { margin: 0, color: '#123d2b', fontSize: '25px', fontWeight: 800 },
    subtitle: { margin: '7px 0 0', color: '#64748b', fontSize: '14px' },
    cards: {
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))',
        gap: '16px',
        marginBottom: '24px',
    },
    card: {
        background: '#fff',
        border: '1px solid #e2e8f0',
        borderRadius: '13px',
        padding: '20px',
    },
    cardLabel: { color: '#64748b', fontSize: '13px', marginBottom: '9px' },
    cardValue: { color: '#123d2b', fontSize: '28px', fontWeight: 800 },
    panel: {
        background: '#fff',
        border: '1px solid #e2e8f0',
        borderRadius: '13px',
        overflow: 'hidden',
    },
    panelHeader: {
        padding: '17px 20px',
        borderBottom: '1px solid #e2e8f0',
        color: '#123d2b',
        fontWeight: 700,
    },
    tableWrap: { overflowX: 'auto' },
    table: { width: '100%', borderCollapse: 'collapse', minWidth: '1050px' },
    th: {
        textAlign: 'left',
        padding: '13px 15px',
        background: '#f8fafc',
        color: '#64748b',
        fontSize: '11px',
        textTransform: 'uppercase',
        letterSpacing: '.04em',
        whiteSpace: 'nowrap',
    },
    td: {
        padding: '15px',
        borderTop: '1px solid #f1f5f9',
        color: '#334155',
        fontSize: '13px',
        whiteSpace: 'nowrap',
    },
    empty: { padding: '45px 20px', textAlign: 'center', color: '#64748b' },
    link: {
        color: '#218653',
        textDecoration: 'none',
        fontWeight: 600,
        fontSize: '13px',
    },
};

function formatBytes(value) {
    const bytes = Number(value);

    if (!Number.isFinite(bytes) || bytes <= 0) return '0 B';

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const index = Math.min(
        Math.floor(Math.log(bytes) / Math.log(1024)),
        units.length - 1
    );

    return `${(bytes / Math.pow(1024, index)).toFixed(index === 0 ? 0 : 2)} ${units[index]}`;
}

export default function OnlineUsers({
    routers = [],
    users = [],
    totalOnlineUsers = 0,
}) {
    const safeRouters = Array.isArray(routers) ? routers : [];
    const safeUsers = Array.isArray(users) ? users : [];

    const freshRouters = safeRouters.filter(
        (router) => router.telemetry_fresh
    ).length;

    const staleRouters = safeRouters.length - freshRouters;

    return (
        <AuthenticatedLayout>
            <Head title="Online Hotspot Users" />

            <div style={styles.page}>
                <div style={styles.header}>
                    <div>
                        <h1 style={styles.title}>Online Users</h1>
                        <p style={styles.subtitle}>
                            Watumiaji waliounganishwa moja kwa moja kwenye MikroTik Hotspot.
                        </p>
                    </div>

                    <Link href="/network-management/hotspot" style={styles.link}>
                        Hotspot Management →
                    </Link>
                </div>

                <div style={styles.cards}>
                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Online Users</div>
                        <div style={styles.cardValue}>{totalOnlineUsers}</div>
                    </div>

                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Routers reporting live</div>
                        <div style={styles.cardValue}>{freshRouters}</div>
                    </div>

                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Routers with stale data</div>
                        <div style={styles.cardValue}>{staleRouters}</div>
                    </div>
                </div>

                <section style={styles.panel}>
                    <div style={styles.panelHeader}>
                        Active MikroTik Hotspot Sessions
                    </div>

                    {safeUsers.length === 0 ? (
                        <div style={styles.empty}>
                            <div style={{
                                fontSize: '30px',
                                marginBottom: '10px',
                            }}>
                                👥
                            </div>
                            <strong style={{ color: '#123d2b' }}>
                                Hakuna online users waliothibitishwa.
                            </strong>
                            <p style={{ fontSize: '13px', marginBottom: 0 }}>
                                Hakuna session iliyoripotiwa na MikroTik routers zenye telemetry mpya.
                            </p>
                        </div>
                    ) : (
                        <div style={styles.tableWrap}>
                            <table style={styles.table}>
                                <thead>
                                    <tr>
                                        <th style={styles.th}>Username</th>
                                        <th style={styles.th}>IP Address</th>
                                        <th style={styles.th}>MAC Address</th>
                                        <th style={styles.th}>Uptime</th>
                                        <th style={styles.th}>Download</th>
                                        <th style={styles.th}>Upload</th>
                                        <th style={styles.th}>Router</th>
                                        <th style={styles.th}>Site</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {safeUsers.map((user, index) => (
                                        <tr key={`${user.router_id || user.router_name}-${user.mac_address || index}`}>
                                            <td style={styles.td}>
                                                <strong style={{ color: '#123d2b' }}>
                                                    {user.user || '—'}
                                                </strong>
                                            </td>
                                            <td style={styles.td}>{user.address || '—'}</td>
                                            <td style={styles.td}>{user.mac_address || '—'}</td>
                                            <td style={styles.td}>{user.uptime || '—'}</td>
                                            <td style={styles.td}>{formatBytes(user.bytes_in)}</td>
                                            <td style={styles.td}>{formatBytes(user.bytes_out)}</td>
                                            <td style={styles.td}>{user.router_name || '—'}</td>
                                            <td style={styles.td}>{user.site_name || '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <p style={{
                    color: '#64748b',
                    fontSize: '12px',
                    lineHeight: 1.6,
                    marginTop: '14px',
                }}>
                    Chanzo cha taarifa: MikroTik RouterOS /ip hotspot active.
                    Hii si orodha ya Laravel WifiSessions. Data inahesabiwa live
                    tu pale router inapokuwa imeripoti telemetry ndani ya muda unaokubalika.
                </p>
            </div>
        </AuthenticatedLayout>
    );
}
