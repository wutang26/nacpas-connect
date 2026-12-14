import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';

const styles = {
    page: { padding: '24px', maxWidth: '1400px', margin: '0 auto' },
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
        gridTemplateColumns: 'repeat(auto-fit, minmax(190px, 1fr))',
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
        marginBottom: '18px',
    },
    panelHeader: {
        padding: '17px 20px',
        borderBottom: '1px solid #e2e8f0',
        fontWeight: 700,
        color: '#123d2b',
    },
    tableWrap: { overflowX: 'auto' },
    table: { width: '100%', borderCollapse: 'collapse', minWidth: '700px' },
    th: {
        textAlign: 'left',
        padding: '13px 16px',
        background: '#f8fafc',
        color: '#64748b',
        fontSize: '12px',
        textTransform: 'uppercase',
        letterSpacing: '.04em',
    },
    td: {
        padding: '15px 16px',
        borderTop: '1px solid #f1f5f9',
        color: '#334155',
        fontSize: '14px',
    },
    empty: { padding: '35px 20px', textAlign: 'center', color: '#64748b' },
    link: {
        color: '#218653',
        textDecoration: 'none',
        fontWeight: 600,
        fontSize: '13px',
    },
};

function Status({ fresh }) {
    return (
        <span style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: '6px',
            padding: '5px 10px',
            borderRadius: '20px',
            background: fresh ? '#dcfce7' : '#fef3c7',
            color: fresh ? '#166534' : '#92400e',
            fontSize: '12px',
            fontWeight: 700,
            whiteSpace: 'nowrap',
        }}>
            <span>{fresh ? '●' : '●'}</span>
            {fresh ? 'Live telemetry' : 'Data stale / unavailable'}
        </span>
    );
}

export default function Hotspot({
    routers = [],
    serverCount = 0,
    onlineRouterCount = 0,
}) {
    const safeRouters = Array.isArray(routers) ? routers : [];

    return (
        <AuthenticatedLayout>
            <Head title="Hotspot Management" />

            <div style={styles.page}>
                <div style={styles.header}>
                    <div>
                        <h1 style={styles.title}>Hotspot Management</h1>
                        <p style={styles.subtitle}>
                            Manage na kufuatilia Hotspot Servers kutoka MikroTik routers.
                        </p>
                    </div>

                    <Link href="/network-integrations/mikrotik" style={styles.link}>
                        MikroTik Management →
                    </Link>
                </div>

                <div style={styles.cards}>
                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Hotspot Servers</div>
                        <div style={styles.cardValue}>{serverCount}</div>
                    </div>

                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Routers reporting live data</div>
                        <div style={styles.cardValue}>{onlineRouterCount}</div>
                    </div>

                    <div style={styles.card}>
                        <div style={styles.cardLabel}>Registered MikroTik routers</div>
                        <div style={styles.cardValue}>{safeRouters.length}</div>
                    </div>
                </div>

                <section style={styles.panel}>
                    <div style={styles.panelHeader}>
                        Router Hotspot Servers
                    </div>

                    {safeRouters.length === 0 ? (
                        <div style={styles.empty}>
                            Hakuna MikroTik router inayopatikana kwenye site unazoruhusiwa kuona.
                        </div>
                    ) : (
                        safeRouters.map((router) => {
                            const servers = router.telemetry_fresh
                                ? router.hotspot_servers || []
                                : [];

                            return (
                                <div key={router.id} style={{
                                    borderBottom: '1px solid #e2e8f0',
                                }}>
                                    <div style={{
                                        padding: '16px 20px',
                                        display: 'flex',
                                        justifyContent: 'space-between',
                                        alignItems: 'center',
                                        flexWrap: 'wrap',
                                        gap: '10px',
                                    }}>
                                        <div>
                                            <strong style={{ color: '#123d2b' }}>
                                                {router.router_name}
                                            </strong>
                                            <div style={{
                                                color: '#64748b',
                                                fontSize: '12px',
                                                marginTop: '4px',
                                            }}>
                                                Site: {router.site_name || 'Unknown'}
                                                {router.router_model
                                                    ? ` · ${router.router_model}`
                                                    : ''}
                                            </div>
                                        </div>
                                        <Status fresh={router.telemetry_fresh} />
                                    </div>

                                    {!router.telemetry_fresh ? (
                                        <div style={{
                                            padding: '0 20px 16px',
                                            color: '#92400e',
                                            fontSize: '13px',
                                        }}>
                                            Taarifa za router hazijapokelewa ndani ya sekunde 90.
                                            Hali ya servers haijathibitishwa.
                                        </div>
                                    ) : servers.length === 0 ? (
                                        <div style={{
                                            padding: '0 20px 16px',
                                            color: '#64748b',
                                            fontSize: '13px',
                                        }}>
                                            Router imeripoti telemetry mpya, lakini hakuna
                                            Hotspot Server iliyoripotiwa.
                                        </div>
                                    ) : (
                                        <div style={styles.tableWrap}>
                                            <table style={styles.table}>
                                                <thead>
                                                    <tr>
                                                        <th style={styles.th}>Server</th>
                                                        <th style={styles.th}>Interface</th>
                                                        <th style={styles.th}>Profile</th>
                                                        <th style={styles.th}>Address Pool</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {servers.map((server, index) => (
                                                        <tr key={`${router.id}-${server.name || index}`}>
                                                            <td style={styles.td}>
                                                                <strong>{server.name || '—'}</strong>
                                                            </td>
                                                            <td style={styles.td}>{server.interface || '—'}</td>
                                                            <td style={styles.td}>{server.profile || '—'}</td>
                                                            <td style={styles.td}>{server.address_pool || '—'}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </div>
                            );
                        })
                    )}
                </section>

                <p style={{
                    color: '#64748b',
                    fontSize: '12px',
                    lineHeight: 1.6,
                }}>
                    Chanzo cha taarifa: MikroTik RouterOS Hotspot server telemetry.
                    Takwimu zisizopokelewa au zilizopitwa na wakati hazionyeshwi kama live.
                </p>
            </div>
        </AuthenticatedLayout>
    );
}
