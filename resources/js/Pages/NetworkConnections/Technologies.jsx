import React from 'react';
import { Head, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './Technologies.css';

const technologies = [
    {
        name: 'TP-Link Omada',
        category: 'CLOUD-MANAGED NETWORK',
        description:
            'Manage Omada access points, captive portal connections and connected clients through the existing Omada integration.',
        status: 'Available',
        statusType: 'available',
        href: '/network-connections',
        icon: '◉',
        action: 'Open Omada management',
    },
    {
        name: 'MikroTik',
        category: 'ROUTER & HOTSPOT MANAGEMENT',
        description:
            'Register MikroTik routers, configure secure communication, monitor commands and manage hotspot client sessions.',
        status: 'Available',
        statusType: 'available',
        href: '/network-integrations/mikrotik',
        icon: '⌁',
        action: 'Open MikroTik setup',
    },
    {
        name: 'Ruijie',
        category: 'NETWORK MANAGEMENT',
        description:
            'Ruijie network integration is planned. Management and device configuration are not available yet.',
        status: 'Coming Soon',
        statusType: 'coming',
        href: null,
        icon: '◇',
        action: 'Not available yet',
    },
];

export default function Technologies() {
    return (
        <AuthenticatedLayout>
            <Head title="Network Technologies" />

            <main className="nt-page">
                <div className="nt-breadcrumb">
                    <Link href="/dashboard">Dashboard</Link>
                    <span>/</span>
                    <strong>Network Technologies</strong>
                </div>

                <header className="nt-heading">
                    <div>
                        <span className="nt-eyebrow">NETWORK INFRASTRUCTURE</span>
                        <h1>Network Technologies</h1>
                        <p>
                            Select the network platform you want to configure
                            and manage within NACPASI Connect.
                        </p>
                    </div>
                    <div className="nt-heading-icon" aria-hidden="true">
                        🌐
                    </div>
                </header>

                <section className="nt-section" aria-labelledby="nt-platforms-title">
                    <div className="nt-section-heading">
                        <div>
                            <h2 id="nt-platforms-title">Available platforms</h2>
                            <p>
                                Each platform has its own management workspace.
                            </p>
                        </div>
                        <span className="nt-count">
                            {technologies.filter((item) => item.href).length} active platforms
                        </span>
                    </div>

                    <div className="nt-grid">
                        {technologies.map((technology) => {
                            const content = (
                                <>
                                    <div className="nt-card-top">
                                        <div className="nt-card-icon" aria-hidden="true">
                                            {technology.icon}
                                        </div>
                                        <span className={`nt-status nt-status-${technology.statusType}`}>
                                            {technology.status}
                                        </span>
                                    </div>

                                    <div className="nt-card-content">
                                        <span className="nt-card-category">
                                            {technology.category}
                                        </span>
                                        <h3>{technology.name}</h3>
                                        <p>{technology.description}</p>
                                    </div>

                                    <div className={`nt-card-action ${!technology.href ? 'nt-card-action-disabled' : ''}`}>
                                        <span>{technology.action}</span>
                                        {technology.href && (
                                            <span aria-hidden="true">→</span>
                                        )}
                                    </div>
                                </>
                            );

                            return technology.href ? (
                                <Link
                                    key={technology.name}
                                    href={technology.href}
                                    className="nt-card nt-card-link"
                                >
                                    {content}
                                </Link>
                            ) : (
                                <article
                                    key={technology.name}
                                    className="nt-card nt-card-disabled"
                                    aria-disabled="true"
                                >
                                    {content}
                                </article>
                            );
                        })}
                    </div>
                </section>

                <aside className="nt-information">
                    <div className="nt-information-icon" aria-hidden="true">ⓘ</div>
                    <div>
                        <h3>Platform integration</h3>
                        <p>
                            Network platforms are managed independently.
                            Device availability and management capabilities
                            depend on the selected platform and its configuration.
                        </p>
                    </div>
                </aside>
            </main>
        </AuthenticatedLayout>
    );
}
