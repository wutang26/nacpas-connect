import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';

const styles = {
    page: {
        padding: '24px',
        maxWidth: '1200px',
        margin: '0 auto',
    },
    header: {
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'center',
        flexWrap: 'wrap',
        gap: '16px',
        marginBottom: '24px',
    },
    title: {
        margin: 0,
        color: '#123d2b',
        fontSize: '25px',
        fontWeight: 800,
    },
    subtitle: {
        margin: '7px 0 0',
        color: '#64748b',
        fontSize: '14px',
    },
    link: {
        color: '#218653',
        textDecoration: 'none',
        fontWeight: 600,
        fontSize: '13px',
    },
    panel: {
        background: '#fff',
        border: '1px solid #e2e8f0',
        borderRadius: '14px',
        padding: '24px',
        marginBottom: '18px',
    },
    status: {
        display: 'inline-flex',
        alignItems: 'center',
        gap: '8px',
        padding: '7px 12px',
        borderRadius: '20px',
        background: '#fef3c7',
        color: '#92400e',
        fontSize: '12px',
        fontWeight: 800,
    },
    heading: {
        color: '#123d2b',
        fontSize: '17px',
        fontWeight: 750,
        margin: '18px 0 8px',
    },
    paragraph: {
        color: '#64748b',
        fontSize: '14px',
        lineHeight: 1.7,
        margin: 0,
    },
    list: {
        color: '#475569',
        fontSize: '14px',
        lineHeight: 2,
        paddingLeft: '20px',
        marginBottom: 0,
    },
    notice: {
        padding: '16px',
        borderRadius: '10px',
        background: '#f8fafc',
        border: '1px solid #e2e8f0',
        color: '#475569',
        fontSize: '13px',
        lineHeight: 1.7,
        marginTop: '20px',
    },
};

export default function SMS({
    smsConfigured = false,
    sendingEnabled = false,
    message = 'SMS provider haijaunganishwa. Hakuna SMS inayotumwa kwa sasa.',
}) {
    const available = Boolean(smsConfigured && sendingEnabled);

    return (
        <AuthenticatedLayout>
            <Head title="SMS Management" />

            <div style={styles.page}>
                <div style={styles.header}>
                    <div>
                        <h1 style={styles.title}>SMS Management</h1>
                        <p style={styles.subtitle}>
                            Usimamizi wa huduma za ujumbe mfupi kwa wateja wa NACPASI.
                        </p>
                    </div>

                    <Link href="/network-management/hotspot" style={styles.link}>
                        Hotspot Management →
                    </Link>
                </div>

                <section style={styles.panel}>
                    <span style={{
                        ...styles.status,
                        background: available ? '#dcfce7' : '#fef3c7',
                        color: available ? '#166534' : '#92400e',
                    }}>
                        ● {available ? 'SMS service configured' : 'SMS service not configured'}
                    </span>

                    <h2 style={styles.heading}>SMS Provider Status</h2>

                    <p style={styles.paragraph}>
                        {message}
                    </p>

                    <div style={styles.notice}>
                        <strong>Huduma ya SMS haijawashwa.</strong>
                        <br />
                        Hatuwezi kutuma au kudai kuwa tumetuma SMS mpaka
                        SMS gateway/provider halisi iunganishwe, credentials
                        zithibitishwe na mfumo ufanyiwe majaribio.
                    </div>
                </section>

                <section style={styles.panel}>
                    <h2 style={{ ...styles.heading, marginTop: 0 }}>
                        Mahitaji kabla ya kuanza kutuma SMS
                    </h2>

                    <ul style={styles.list}>
                        <li>Kuunganisha SMS provider au gateway halisi.</li>
                        <li>Kuweka API credentials kwa usalama upande wa server.</li>
                        <li>Kuthibitisha sender ID na gharama za ujumbe.</li>
                        <li>Kuweka delivery reports na kumbukumbu za ujumbe.</li>
                        <li>Kujaribu kutuma na kupokea delivery status kabla ya production.</li>
                    </ul>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
