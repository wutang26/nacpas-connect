import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import '../Management/Management.css';
import './Customers.css';

export default function Index({
    customers,
    filters = {},
    sites = [],
    statistics = {},
    canManage = false,
}) {
    const { flash = {} } = usePage().props;

    const [search, setSearch] = useState(filters.q || '');
    const [status, setStatus] = useState(filters.status || '');
    const [siteId, setSiteId] = useState(filters.site_id || '');

    const applyFilters = (event) => {
        event.preventDefault();

        router.get('/customers', {
            q: search,
            status,
            site_id: siteId,
        }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const clearFilters = () => {
        setSearch('');
        setStatus('');
        setSiteId('');

        router.get('/customers', {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Customer Management" />

            <div className="management-page customers-page">
                <div className="management-heading">
                    <div>
                        <h1>Customer Management</h1>
                        <p>View customers registered through NACPASI WiFi services.</p>
                    </div>
                </div>

                {flash.success && (
                    <div className="management-alert success">✓ {flash.success}</div>
                )}

                {flash.error && (
                    <div className="management-alert error">{flash.error}</div>
                )}

                <div className="management-stats">
                    {[
                        ['👥', 'Total Customers', statistics.total],
                        ['✓', 'Active Customers', statistics.active],
                        ['⛔', 'Blocked Customers', statistics.blocked],
                    ].map(([icon, label, value]) => (
                        <div className="management-stat" key={label}>
                            <div className="management-stat-icon">{icon}</div>
                            <div>
                                <span>{label}</span>
                                <strong>{value ?? 0}</strong>
                            </div>
                        </div>
                    ))}
                </div>

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>Registered Customers</h3>
                            <p>Search and filter customers across your permitted sites.</p>
                        </div>
                        <span className="management-count">
                            {customers.total} customers
                        </span>
                    </div>

                    <form className="management-filters" onSubmit={applyFilters}>
                        <div className="management-field grow">
                            <label htmlFor="customer-search">Search customers</label>
                            <input
                                id="customer-search"
                                type="search"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Name, phone number or email..."
                            />
                        </div>

                        <div className="management-field customer-filter">
                            <label htmlFor="customer-site">Site</label>
                            <select
                                id="customer-site"
                                value={siteId}
                                onChange={(event) => setSiteId(event.target.value)}
                            >
                                <option value="">All accessible sites</option>
                                {sites.map((site) => (
                                    <option key={site.id} value={site.id}>
                                        {site.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="management-field customer-filter">
                            <label htmlFor="customer-status">Status</label>
                            <select
                                id="customer-status"
                                value={status}
                                onChange={(event) => setStatus(event.target.value)}
                            >
                                <option value="">All statuses</option>
                                <option value="active">Active</option>
                                <option value="blocked">Blocked</option>
                            </select>
                        </div>

                        <button type="submit" className="management-primary">
                            Search
                        </button>
                        <button
                            type="button"
                            className="management-secondary"
                            onClick={clearFilters}
                        >
                            Clear
                        </button>
                    </form>

                    {!customers.data?.length ? (
                        <div className="management-empty customer-empty">
                            <span>👥</span>
                            <h3>No customers found</h3>
                            <p>
                                Customers are registered automatically when they
                                redeem a NACPASI voucher.
                            </p>
                        </div>
                    ) : (
                        <div className="management-table-wrap">
                            <table className="management-table">
                                <thead>
                                    <tr>
                                        <th>Customer</th>
                                        <th>Phone</th>
                                        <th>Site</th>
                                        <th>Vouchers</th>
                                        <th>Subscriptions</th>
                                        <th>Payments</th>
                                        <th>Sessions</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {customers.data.map((customer) => (
                                        <tr key={customer.id}>
                                            <td>
                                                <strong>
                                                    {customer.name || 'WiFi Customer'}
                                                </strong>
                                                <div className="customer-muted">
                                                    {customer.email || 'No email provided'}
                                                </div>
                                            </td>
                                            <td>{customer.phone}</td>
                                            <td>{customer.site?.name || '—'}</td>
                                            <td>{customer.voucher_redemptions_count ?? 0}</td>
                                            <td>{customer.subscriptions_count ?? 0}</td>
                                            <td>{customer.payments_count ?? 0}</td>
                                            <td>{customer.wifi_sessions_count ?? 0}</td>
                                            <td>
                                                <span className={`management-status ${customer.status}`}>
                                                    {customer.status}
                                                </span>
                                            </td>
                                            <td>
                                                <Link
                                                    href={`/customers/${customer.id}`}
                                                    className="customer-view-link"
                                                >
                                                    View details →
                                                </Link>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <div className="management-pagination">
                        <span>
                            Showing {customers.from || 0}–{customers.to || 0}
                            {' '}of {customers.total}
                        </span>
                        <div className="management-pagination-links">
                            {(customers.links || []).map((link, index) =>
                                link.url ? (
                                    <Link
                                        key={index}
                                        href={link.url}
                                        className={link.active ? 'current' : ''}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ) : (
                                    <span
                                        key={index}
                                        className="disabled"
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                )
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
