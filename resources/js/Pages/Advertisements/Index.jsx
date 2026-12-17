import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import './Advertisements.css';

const statusLabels = {
    submitted: 'Imepokelewa',
    under_review: 'Inakaguliwa',
    approved: 'Imeidhinishwa',
    published: 'Imechapishwa',
    rejected: 'Imekataliwa',
};

const statusClasses = {
    submitted: 'ad-status-submitted',
    under_review: 'ad-status-review',
    approved: 'ad-status-approved',
    published: 'ad-status-published',
    rejected: 'ad-status-rejected',
};

function StatCard({ label, value, description }) {
    return (
        <div className="ad-stat-card">
            <span>{label}</span>
            <strong>{value ?? 0}</strong>
            <small>{description}</small>
        </div>
    );
}

function StatusBadge({ status, active }) {
    return (
        <div className="ad-status-cell">
            <span className={`ad-status ${statusClasses[status] || ''}`}>
                {statusLabels[status] || status}
            </span>
            {status === 'published' && (
                <span className={`ad-active ${active ? 'is-active' : ''}`}>
                    {active ? 'Active' : 'Inactive'}
                </span>
            )}
        </div>
    );
}

export default function Index({
    advertisements,
    filters = {},
    organizations = [],
    sites = [],
    statistics = {},
    permissions = {},
}) {
    const { flash = {} } = usePage().props;

    const [search, setSearch] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');
    const [organizationId, setOrganizationId] = useState(
        filters.organization_id || ''
    );
    const [assignments, setAssignments] = useState({});
    const [processingId, setProcessingId] = useState(null);

    const updateAssignment = (id, field, value) => {
        setAssignments(current => ({
            ...current,
            [id]: {
                ...(current[id] || {}),
                [field]: value,
                ...(field === 'organization_id' ? { site_id: '' } : {}),
            },
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();

        router.get('/advertisements', {
            q: search,
            status,
            organization_id: organizationId,
        }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const clearFilters = () => {
        setSearch('');
        setStatus('');
        setOrganizationId('');

        router.get('/advertisements', {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const submitAction = (id, action, data = {}) => {
        setProcessingId(id);

        router.post(`/advertisements/${id}/${action}`, data, {
            preserveScroll: true,
            onFinish: () => setProcessingId(null),
        });
    };

    const assignAdvertisement = (advertisement) => {
        const assignment = assignments[advertisement.id] || {};

        if (!assignment.organization_id) {
            window.alert('Chagua organization kwanza.');
            return;
        }

        submitAction(advertisement.id, 'assign', {
            organization_id: assignment.organization_id,
            site_id: assignment.site_id || null,
        });
    };

    const rejectAdvertisement = (advertisement) => {
        const reason = window.prompt('Andika sababu ya kukataa tangazo hili:');

        if (!reason || !reason.trim()) return;

        submitAction(advertisement.id, 'reject', {
            rejection_reason: reason.trim(),
        });
    };

    const availableSites = (organizationId) => sites.filter(
        site => String(site.organization_id) === String(organizationId)
    );

    const canAssign = Boolean(permissions.canAssign);
    const canReview = Boolean(permissions.canReview);
    const canApprove = Boolean(permissions.canApprove);
    const canPublish = Boolean(permissions.canPublish);
    const canManage = Boolean(permissions.canManage);

    return (
        <AuthenticatedLayout>
            <Head title="Matangazo" />

            <main className="ad-page">
                <header className="ad-page-header">
                    <div>
                        <span className="ad-eyebrow">NACPASI CONNECT</span>
                        <h1>Usimamizi wa Matangazo</h1>
                        <p>
                            Pokea, kagua, idhinisha na simamia matangazo
                            yanayoonekana kwenye captive portal.
                        </p>
                    </div>

                    {permissions.canSubmit && (
                        <Link
                            href="/advertisements/create"
                            className="ad-button ad-button-primary"
                        >
                            + Tengeneza Tangazo
                        </Link>
                    )}
                </header>

                {flash.success && (
                    <div className="ad-alert ad-alert-success">
                        {flash.success}
                    </div>
                )}

                {flash.error && (
                    <div className="ad-alert ad-alert-error">
                        {flash.error}
                    </div>
                )}

                <section className="ad-stats-grid">
                    <StatCard
                        label="Matangazo yote"
                        value={statistics.total}
                        description="Yaliyopo kwenye mfumo"
                    />
                    <StatCard
                        label="Yamepokelewa"
                        value={statistics.submitted}
                        description="Yanasubiri ukaguzi"
                    />
                    <StatCard
                        label="Yanayokaguliwa"
                        value={statistics.under_review}
                        description="Ukaguzi unaendelea"
                    />
                    <StatCard
                        label="Yameidhinishwa"
                        value={statistics.approved}
                        description="Yanasubiri kuchapishwa"
                    />
                    <StatCard
                        label="Yamechapishwa"
                        value={statistics.published}
                        description="Matangazo active"
                    />
                    <StatCard
                        label="Yaliyokataliwa"
                        value={statistics.rejected}
                        description="Hayajaidhinishwa"
                    />
                    {permissions.isSuperAdmin && (
                        <StatCard
                            label="Hayajapangiwa"
                            value={statistics.unassigned}
                            description="Maombi mapya ya umma"
                        />
                    )}
                </section>

                <section className="ad-panel">
                    <div className="ad-panel-heading">
                        <div>
                            <h2>Orodha ya Matangazo</h2>
                            <p>
                                Tafuta na chuja matangazo kulingana na hali
                                na organization.
                            </p>
                        </div>
                        <span className="ad-record-count">
                            {advertisements?.total || 0} records
                        </span>
                    </div>

                    <form className="ad-filters" onSubmit={applyFilters}>
                        <div className="ad-field ad-search-field">
                            <label htmlFor="ad-search">Tafuta tangazo</label>
                            <input
                                id="ad-search"
                                type="search"
                                value={search}
                                onChange={event => setSearch(event.target.value)}
                                placeholder="Jina, biashara au kichwa cha tangazo..."
                            />
                        </div>

                        <div className="ad-field">
                            <label htmlFor="ad-status">Hali ya tangazo</label>
                            <select
                                id="ad-status"
                                value={status}
                                onChange={event => setStatus(event.target.value)}
                            >
                                <option value="">Hali zote</option>
                                {Object.entries(statusLabels).map(([value, label]) => (
                                    <option key={value} value={value}>{label}</option>
                                ))}
                            </select>
                        </div>

                        <div className="ad-field">
                            <label htmlFor="ad-organization">Organization</label>
                            <select
                                id="ad-organization"
                                value={organizationId}
                                onChange={event => setOrganizationId(event.target.value)}
                            >
                                <option value="">Organizations zote</option>
                                {organizations.map(organization => (
                                    <option key={organization.id} value={organization.id}>
                                        {organization.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="ad-filter-actions">
                            <button className="ad-button ad-button-primary" type="submit">
                                Tafuta
                            </button>
                            <button
                                className="ad-button ad-button-light"
                                type="button"
                                onClick={clearFilters}
                            >
                                Futa filters
                            </button>
                        </div>
                    </form>

                    <div className="ad-table-wrap">
                        <table className="ad-table">
                            <thead>
                                <tr>
                                    <th>Tangazo</th>
                                    <th>Advertiser</th>
                                    <th>Organization / Site</th>
                                    <th>Hali</th>
                                    <th>Tarehe</th>
                                    <th>Vitendo</th>
                                </tr>
                            </thead>

                            <tbody>
                                {advertisements?.data?.length ? (
                                    advertisements.data.map(advertisement => {
                                        const assignment = assignments[advertisement.id] || {};
                                        const rowSites = availableSites(
                                            assignment.organization_id
                                        );
                                        const isProcessing =
                                            processingId === advertisement.id;

                                        const isUnassigned =
                                            !advertisement.organization_id &&
                                            !advertisement.site_id;

                                        return (
                                            <tr key={advertisement.id}>
                                                <td>
                                                    <div className="ad-title-cell">
                                                        {advertisement.image_path ? (
                                                            <img
                                                                src={advertisement.image_url}
                                                                alt={advertisement.image_alt || advertisement.title}
                                                            />
                                                        ) : (
                                                            <div className="ad-image-placeholder">AD</div>
                                                        )}
                                                        <div>
                                                            <strong>{advertisement.title}</strong>
                                                            <small>{advertisement.message}</small>
                                                        </div>
                                                    </div>
                                                </td>

                                                <td>
                                                    <strong>{advertisement.business_name || advertisement.advertiser_name}</strong>
                                                    <small>{advertisement.contact_email || advertisement.contact_phone || '—'}</small>
                                                </td>

                                                <td>
                                                    <strong>{advertisement.organization?.name || 'Haijapangiwa'}</strong>
                                                    <small>{advertisement.site?.name || (advertisement.organization_id ? 'Organization-wide' : '—')}</small>
                                                </td>

                                                <td>
                                                    <StatusBadge
                                                        status={advertisement.status}
                                                        active={advertisement.is_active}
                                                    />
                                                </td>

                                                <td>
                                                    <span>{advertisement.submitted_at ? new Date(advertisement.submitted_at).toLocaleDateString() : '—'}</span>
                                                </td>

                                                <td>
                                                    <div className="ad-actions">
                                                        {isUnassigned && canAssign && (
                                                            <div className="ad-assignment-box">
                                                                <strong>Pangia tenant</strong>

                                                                <select
                                                                    aria-label="Chagua organization"
                                                                    value={assignment.organization_id || ''}
                                                                    onChange={event => updateAssignment(
                                                                        advertisement.id,
                                                                        'organization_id',
                                                                        event.target.value
                                                                    )}
                                                                >
                                                                    <option value="">Chagua organization</option>
                                                                    {organizations.map(organization => (
                                                                        <option key={organization.id} value={organization.id}>
                                                                            {organization.name}
                                                                        </option>
                                                                    ))}
                                                                </select>

                                                                <select
                                                                    aria-label="Chagua site"
                                                                    value={assignment.site_id || ''}
                                                                    onChange={event => updateAssignment(
                                                                        advertisement.id,
                                                                        'site_id',
                                                                        event.target.value
                                                                    )}
                                                                    disabled={!assignment.organization_id}
                                                                >
                                                                    <option value="">Organization-wide</option>
                                                                    {rowSites.map(site => (
                                                                        <option key={site.id} value={site.id}>
                                                                            {site.name}
                                                                        </option>
                                                                    ))}
                                                                </select>

                                                                <button
                                                                    type="button"
                                                                    className="ad-button ad-button-primary"
                                                                    disabled={isProcessing || !assignment.organization_id}
                                                                    onClick={() => assignAdvertisement(advertisement)}
                                                                >
                                                                    {isProcessing ? 'Inahifadhi...' : 'Pangia'}
                                                                </button>
                                                            </div>
                                                        )}

                                                        {!isUnassigned && (
                                                            <>
                                                                {canManage && (
                                                                    <Link
                                                                        href={`/advertisements/${advertisement.id}/edit`}
                                                                        className="ad-button ad-button-light"
                                                                    >
                                                                        Hariri
                                                                    </Link>
                                                                )}

                                                                {advertisement.status === 'submitted' && canReview && (
                                                                    <button
                                                                        type="button"
                                                                        className="ad-button ad-button-light"
                                                                        disabled={isProcessing}
                                                                        onClick={() => submitAction(advertisement.id, 'review')}
                                                                    >
                                                                        Anza ukaguzi
                                                                    </button>
                                                                )}

                                                                {advertisement.status === 'under_review' && canApprove && (
                                                                    <button
                                                                        type="button"
                                                                        className="ad-button ad-button-primary"
                                                                        disabled={isProcessing}
                                                                        onClick={() => submitAction(advertisement.id, 'approve')}
                                                                    >
                                                                        Idhinisha
                                                                    </button>
                                                                )}

                                                                {advertisement.status === 'approved' && canPublish && (
                                                                    <button
                                                                        type="button"
                                                                        className="ad-button ad-button-primary"
                                                                        disabled={isProcessing}
                                                                        onClick={() => submitAction(advertisement.id, 'publish')}
                                                                    >
                                                                        Chapisha
                                                                    </button>
                                                                )}

                                                                {['submitted', 'under_review'].includes(advertisement.status) && canReview && (
                                                                    <button
                                                                        type="button"
                                                                        className="ad-button ad-button-danger"
                                                                        disabled={isProcessing}
                                                                        onClick={() => rejectAdvertisement(advertisement)}
                                                                    >
                                                                        Kataa
                                                                    </button>
                                                                )}

                                                                {advertisement.status === 'published' &&
                                                                    advertisement.is_active &&
                                                                    canPublish && (
                                                                        <button
                                                                            type="button"
                                                                            className="ad-button ad-button-danger"
                                                                            disabled={isProcessing}
                                                                            onClick={() => {
                                                                                if (window.confirm('Unataka kusitisha tangazo hili?')) {
                                                                                    submitAction(advertisement.id, 'deactivate');
                                                                                }
                                                                            }}
                                                                        >
                                                                            Sitisha
                                                                        </button>
                                                                    )}
                                                            </>
                                                        )}

                                                        {isProcessing && (
                                                            <small className="ad-processing">Inachakata...</small>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })
                                ) : (
                                    <tr>
                                        <td colSpan="6">
                                            <div className="ad-empty">
                                                <strong>Hakuna matangazo yaliyopatikana</strong>
                                                <span>Matangazo yataonekana hapa baada ya kuwasilishwa.</span>
                                            </div>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    {advertisements?.links?.length > 0 && (
                        <nav className="ad-pagination" aria-label="Pagination">
                            {advertisements.links.map((link, index) => (
                                <button
                                    key={index}
                                    type="button"
                                    disabled={!link.url || link.active}
                                    className={link.active ? 'is-current' : ''}
                                    onClick={() => link.url && router.visit(link.url, {
                                        preserveScroll: true,
                                        preserveState: true,
                                    })}
                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                />
                            ))}
                        </nav>
                    )}
                </section>
            </main>
        </AuthenticatedLayout>
    );
}
