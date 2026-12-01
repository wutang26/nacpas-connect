import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import '../Management/Management.css';
import './Customers.css';

const dateTime = (value) => {
    if (!value) return '—';

    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? '—'
        : date.toLocaleString('en-GB', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
};

const money = (amount, currency = 'TZS') =>
    `${currency} ${Number(amount || 0).toLocaleString('en-US', {
        maximumFractionDigits: 2,
    })}`;

const Status = ({ value }) => (
    <span className={`management-status ${value || 'inactive'}`}>
        {value || 'unknown'}
    </span>
);

export default function Show({ customer, canManage = false }) {
    const { flash = {} } = usePage().props;

    const form = useForm({
        name: customer.name || '',
        email: customer.email || '',
        status: customer.status || 'active',
    });

    const redemptions = customer.voucher_redemptions || [];
    const subscriptions = customer.subscriptions || [];
    const payments = customer.payments || [];
    const sessions = customer.wifi_sessions || [];

    const submit = (event) => {
        event.preventDefault();

        form.put(`/customers/${customer.id}`, {
            preserveScroll: true,
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title={`Customer ${customer.phone}`} />

            <div className="management-page customers-page">
                <div className="management-heading">
                    <div>
                        <h1>Customer Profile</h1>
                        <p>
                            {customer.name || 'WiFi Customer'} · {customer.phone}
                        </p>
                    </div>
                    <Link href="/customers" className="management-secondary">
                        ← Back to Customers
                    </Link>
                </div>

                {flash.success && (
                    <div className="management-alert success">✓ {flash.success}</div>
                )}
                {flash.error && (
                    <div className="management-alert error">{flash.error}</div>
                )}

                <div className="management-stats">
                    {[
                        ['🎟️', 'Voucher Redemptions', redemptions.length],
                        ['🔄', 'Subscriptions', subscriptions.length],
                        ['💳', 'Payments', payments.length],
                        ['📡', 'WiFi Sessions', sessions.length],
                    ].map(([icon, label, value]) => (
                        <div className="management-stat" key={label}>
                            <div className="management-stat-icon">{icon}</div>
                            <div><span>{label}</span><strong>{value}</strong></div>
                        </div>
                    ))}
                </div>

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>Customer Information</h3>
                            <p>Account details and registered WiFi location.</p>
                        </div>
                        <Status value={customer.status} />
                    </div>

                    <div className="management-detail-grid">
                        <div className="management-detail">
                            <span>Customer Name</span>
                            <strong>{customer.name || 'Not provided'}</strong>
                        </div>
                        <div className="management-detail">
                            <span>Phone Number</span>
                            <strong>{customer.phone}</strong>
                        </div>
                        <div className="management-detail">
                            <span>Email Address</span>
                            <strong>{customer.email || 'Not provided'}</strong>
                        </div>
                        <div className="management-detail">
                            <span>Registered Site</span>
                            <strong>{customer.site?.name || '—'}</strong>
                        </div>
                        <div className="management-detail">
                            <span>Customer Since</span>
                            <strong>{dateTime(customer.created_at)}</strong>
                        </div>
                        <div className="management-detail">
                            <span>Last Updated</span>
                            <strong>{dateTime(customer.updated_at)}</strong>
                        </div>
                    </div>
                </div>

                {canManage && (
                    <div className="management-panel">
                        <div className="management-panel-heading">
                            <div>
                                <h3>Edit Customer</h3>
                                <p>Phone number and registered site cannot be changed here.</p>
                            </div>
                        </div>

                        <form onSubmit={submit} className="customer-edit-form">
                            <div className="management-field">
                                <label htmlFor="customer-name">Full name</label>
                                <input
                                    id="customer-name"
                                    value={form.data.name}
                                    onChange={(event) => form.setData('name', event.target.value)}
                                    maxLength={255}
                                />
                                {form.errors.name && (
                                    <small className="customer-error">{form.errors.name}</small>
                                )}
                            </div>

                            <div className="management-field">
                                <label htmlFor="customer-email">Email address</label>
                                <input
                                    id="customer-email"
                                    type="email"
                                    value={form.data.email}
                                    onChange={(event) => form.setData('email', event.target.value)}
                                    maxLength={255}
                                />
                                {form.errors.email && (
                                    <small className="customer-error">{form.errors.email}</small>
                                )}
                            </div>

                            <div className="management-field">
                                <label htmlFor="customer-edit-status">Account status</label>
                                <select
                                    id="customer-edit-status"
                                    value={form.data.status}
                                    onChange={(event) => form.setData('status', event.target.value)}
                                >
                                    <option value="active">Active</option>
                                    <option value="blocked">Blocked</option>
                                </select>
                                {form.errors.status && (
                                    <small className="customer-error">{form.errors.status}</small>
                                )}
                            </div>

                            <button
                                type="submit"
                                className="management-primary"
                                disabled={form.processing}
                            >
                                {form.processing ? 'Saving...' : 'Save Changes'}
                            </button>
                        </form>
                    </div>
                )}

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>Voucher Redemption History</h3>
                            <p>Vouchers redeemed by this customer.</p>
                        </div>
                    </div>

                    {redemptions.length === 0 ? (
                        <div className="management-empty">No voucher redemptions recorded.</div>
                    ) : (
                        <div className="management-table-wrap">
                            <table className="management-table">
                                <thead>
                                    <tr>
                                        <th>Voucher</th>
                                        <th>Package</th>
                                        <th>Agent</th>
                                        <th>Redeemed At</th>
                                        <th>Redemption Status</th>
                                        <th>WiFi Session</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {redemptions.map((item) => (
                                        <tr key={item.id}>
                                            <td>
                                                {item.voucher?.code_suffix
                                                    ? `••••${item.voucher.code_suffix}`
                                                    : `Redemption #${item.id}`}
                                            </td>
                                            <td>{item.package?.name || '—'}</td>
                                            <td>{item.agent?.user?.name || 'Direct customer'}</td>
                                            <td>{dateTime(item.redeemed_at || item.created_at)}</td>
                                            <td><Status value={item.status || item.voucher?.status} /></td>
                                            <td>
                                                {item.wifi_session
                                                    ? <Status value={item.wifi_session.status} />
                                                    : 'Not linked'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>WiFi Subscriptions</h3>
                            <p>Customer package purchases and subscription status.</p>
                        </div>
                    </div>

                    {subscriptions.length === 0 ? (
                        <div className="management-empty">No subscriptions recorded.</div>
                    ) : (
                        <div className="management-table-wrap">
                            <table className="management-table">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>Package</th>
                                        <th>Amount</th>
                                        <th>Started</th>
                                        <th>Expires</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {subscriptions.map((item) => (
                                        <tr key={item.id}>
                                            <td>{item.reference || `#${item.id}`}</td>
                                            <td>{item.package?.name || item.package_name || '—'}</td>
                                            <td>{money(item.amount, item.currency)}</td>
                                            <td>{dateTime(item.starts_at || item.created_at)}</td>
                                            <td>{dateTime(item.expires_at)}</td>
                                            <td><Status value={item.status} /></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>Payment History</h3>
                            <p>Recorded customer payments.</p>
                        </div>
                    </div>

                    {payments.length === 0 ? (
                        <div className="management-empty">No payments recorded.</div>
                    ) : (
                        <div className="management-table-wrap">
                            <table className="management-table">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>Provider</th>
                                        <th>Amount</th>
                                        <th>Phone</th>
                                        <th>Paid At</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payments.map((item) => (
                                        <tr key={item.id}>
                                            <td>{item.internal_reference || item.provider_reference || `#${item.id}`}</td>
                                            <td>{item.provider || '—'}</td>
                                            <td>{money(item.amount, item.currency)}</td>
                                            <td>{item.phone || customer.phone}</td>
                                            <td>{dateTime(item.paid_at || item.created_at)}</td>
                                            <td><Status value={item.status} /></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>

                <div className="management-panel">
                    <div className="management-panel-heading">
                        <div>
                            <h3>WiFi Session History</h3>
                            <p>Devices and network sessions associated with this customer.</p>
                        </div>
                    </div>

                    {sessions.length === 0 ? (
                        <div className="management-empty">No WiFi sessions recorded.</div>
                    ) : (
                        <div className="management-table-wrap">
                            <table className="management-table">
                                <thead>
                                    <tr>
                                        <th>Device MAC</th>
                                        <th>IP Address</th>
                                        <th>Started</th>
                                        <th>Expires</th>
                                        <th>Ended</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {sessions.map((item) => (
                                        <tr key={item.id}>
                                            <td>{item.client_mac || '—'}</td>
                                            <td>{item.client_ip || '—'}</td>
                                            <td>{dateTime(item.started_at)}</td>
                                            <td>{dateTime(item.expires_at)}</td>
                                            <td>{dateTime(item.ended_at)}</td>
                                            <td><Status value={item.status} /></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
