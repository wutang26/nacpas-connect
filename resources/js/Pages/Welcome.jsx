
import { Head, Link } from '@inertiajs/react';
import './Welcome.css';

const formatPrice = (amount, currency = 'TZS') => {
    const value = Number(amount || 0);

    return `${currency} ${value.toLocaleString('en-TZ', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })}`;
};

const formatLimit = (value) => {
    const number = Number(value ?? 0);

    return number >= 999999
        ? 'Unlimited'
        : number.toLocaleString('en-TZ');
};

const CUSTOM_PLAN = {
    id: 'custom-plan',
    name: 'Custom Plan',
    code: 'custom',
    description:
        'A tailored solution designed around your business requirements.',
    price_monthly: 0,
    price_annual: 0,
    currency: 'TZS',
    max_sites: 999999,
    max_users: 999999,
    max_devices: 999999,
    features: [
        'Custom subscription pricing',
        'Flexible site and device limits',
        'Tailored platform configuration',
        'Dedicated onboarding and support',
        'Business-specific requirements',
    ],
};

export default function Welcome({
    canLogin,
    canRegister,
    platformStats = {
        organizations: 0,
        sites: 0,
        customers: 0,
    },
    saasPlans = [],
}) {
    const portalUrl = '/portal/nacpas-main-site';

    const features = [
        {
            icon: '📡',
            title: 'WiFi Hotspot Management',
            description:
                'Manage your WiFi hotspots, access points, connected devices and internet users from one central dashboard.',
        },
        {
            icon: '💳',
            title: 'Smart Billing & Payments',
            description:
                'Sell internet packages, manage payments and track customer transactions with ease.',
        },
        {
            icon: '🏢',
            title: 'Multi-Site Management',
            description:
                'Manage multiple hotspot locations, branches and WiFi packages from one account.',
        },
        {
            icon: '📊',
            title: 'Reports & Analytics',
            description:
                'Monitor sales, internet usage, active sessions and business performance in real time.',
        },
        {
            icon: '📱',
            title: 'QR Code Access',
            description:
                'Make it easier for customers to connect to your WiFi through QR-assisted onboarding.',
        },
        {
            icon: '🔐',
            title: 'Secure Network Control',
            description:
                'Control customer access, manage sessions and monitor your network securely.',
        },
    ];

    // Keep database plans and add Custom Plan only when it is missing.
    const existingPlans = Array.isArray(saasPlans) ? saasPlans : [];

    const pricingPlans = [
        ...existingPlans.filter((plan) => plan.code !== 'custom'),
        existingPlans.find((plan) => plan.code === 'custom') || CUSTOM_PLAN,
    ];

    const whatsappMessage = encodeURIComponent(
        'Hello NACPASI, I would like to get a quotation for the Custom Plan. Please share more details.'
    );

    const whatsappUrl = `https://wa.me/255746856656?text=${whatsappMessage}`;

    return (
        <>
            <Head title="NACPASI Connect - Smart WiFi Management" />

            <div className="welcome-page">

                {/* NAVIGATION */}
                <header className="welcome-navbar">
                    <div className="welcome-nav-container">
                        <Link href="/" className="welcome-brand">
                            <img
                                src="/images/logo.png"
                                alt="NACPASI Connect"
                            />

                            <div>
                                <strong>NACPASI Connect</strong>
                                <span>Smart WiFi Management</span>
                            </div>
                        </Link>

                        <nav className="welcome-nav-links">
                            <a href="#home">Home</a>
                            <a href="#features">Features</a>
                            <a href="#about">Pricing</a>
                            <a href="#contact">Contact</a>
                        </nav>

                        <div className="welcome-nav-actions">
                            <Link
                                href={portalUrl}
                                className="nav-portal-link"
                            >
                                <span>📶</span>
                                WiFi Portal
                            </Link>

                            {canLogin && (
                                <Link href="/login" className="nav-login">
                                    Sign In
                                </Link>
                            )}

                            {canRegister && (
                                <Link
                                    href="/register"
                                    className="nav-register"
                                >
                                    Get Started
                                </Link>
                            )}
                        </div>
                    </div>
                </header>

                {/* HERO */}
                <section className="welcome-hero" id="home">
                    <div className="welcome-hero-container">
                        <div className="welcome-hero-content">
                            <div className="hero-label">
                                <span className="hero-label-dot"></span>
                                THE SMARTER WAY TO MANAGE WIFI
                            </div>

                            <h1>
                                Manage Your WiFi Business.
                                <span> Connect More People.</span>
                            </h1>

                            <p>
                                NACPASI Connect is an intelligent WiFi hotspot
                                management and billing platform designed to
                                help internet service providers and hotspot
                                businesses manage customers, packages,
                                payments and networks in one place.
                            </p>

                            <div className="hero-actions">
                                {canRegister && (
                                    <Link
                                        href="/register"
                                        className="hero-primary-button"
                                    >
                                        Get Started
                                        <span>→</span>
                                    </Link>
                                )}

                                {canLogin && (
                                    <Link
                                        href="/login"
                                        className="hero-secondary-button"
                                    >
                                        Sign In
                                    </Link>
                                )}

                                <Link
                                    href={portalUrl}
                                    className="hero-portal-button"
                                >
                                    <span>📶</span>
                                    Connect to WiFi
                                </Link>
                            </div>

                            <div className="hero-trust">
                                <div className="trust-icon">✓</div>
                                <span>
                                    Centralized management. Smarter business.
                                </span>
                            </div>
                        </div>

                        {/* DASHBOARD PREVIEW */}
                        <div className="hero-visual">
                            <div className="dashboard-preview">
                                <div className="preview-topbar">
                                    <div className="preview-brand">
                                        <img
                                            src="/images/logo.png"
                                            alt=""
                                        />
                                        <span>NACPASI Connect</span>
                                    </div>

                                    <div className="preview-status">
                                        <span></span>
                                        Network Online
                                    </div>
                                </div>

                                <div className="preview-body">
                                    <div className="preview-heading">
                                        <div>
                                            <small>OVERVIEW</small>
                                            <h3>Dashboard</h3>
                                        </div>

                                        <span className="preview-date">
                                            Platform Overview
                                        </span>
                                    </div>

                                    {/* LIVE DATABASE STATISTICS */}
                                    <div className="preview-stats">
                                        <div className="preview-stat">
                                            <span>Organizations</span>
                                            <strong>
                                                {Number(
                                                    platformStats.organizations
                                                ).toLocaleString()}
                                            </strong>
                                            <small>Managed businesses</small>
                                        </div>

                                        <div className="preview-stat">
                                            <span>Hotspot Sites</span>
                                            <strong>
                                                {Number(
                                                    platformStats.sites
                                                ).toLocaleString()}
                                            </strong>
                                            <small>Connected locations</small>
                                        </div>

                                        <div className="preview-stat">
                                            <span>WiFi Customers</span>
                                            <strong>
                                                {Number(
                                                    platformStats.customers
                                                ).toLocaleString()}
                                            </strong>
                                            <small>Customer accounts</small>
                                        </div>
                                    </div>

                                    <div className="preview-network">
                                        <div className="network-heading">
                                            <strong>Network Management</strong>
                                            <span>System overview</span>
                                        </div>

                                        <div className="network-illustration">
                                            <div className="network-line line-one"></div>
                                            <div className="network-line line-two"></div>
                                            <div className="network-line line-three"></div>
                                            <div className="network-line line-four"></div>

                                            <div className="network-center">
                                                <div className="wifi-pulse pulse-one"></div>
                                                <div className="wifi-pulse pulse-two"></div>
                                                <div className="wifi-pulse pulse-three"></div>

                                                <div className="wifi-center-content">
                                                    <span className="wifi-symbol">⌁</span>
                                                    <strong>WiFi</strong>
                                                    <small>
                                                        <span className="wifi-online-dot"></span>
                                                        Connected
                                                    </small>
                                                </div>
                                            </div>

                                            <div className="network-node node-one">
                                                <span>📱</span>
                                            </div>

                                            <div className="network-node node-two">
                                                <span>💻</span>
                                            </div>

                                            <div className="network-node node-three">
                                                <span>📡</span>
                                            </div>

                                            <div className="network-node node-four">
                                                <span>📲</span>
                                            </div>
                                        </div>
                                    </div>

                                    <div className="preview-footer">
                                        <span>● All systems operational</span>
                                        <span>Powered by NAC Technologies</span>
                                    </div>
                                </div>
                            </div>

                            <div className="floating-card floating-card-one">
                                <div className="floating-card-icon">✓</div>
                                <div>
                                    <strong>Smart Payments</strong>
                                    <span>Payment management</span>
                                </div>
                            </div>

                            <div className="floating-card floating-card-two">
                                <div className="floating-card-icon">📡</div>
                                <div>
                                    <strong>WiFi Connected</strong>
                                    <span>Network monitoring</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* FEATURES */}
                <section className="welcome-features" id="features">
                    <div className="welcome-section-container">
                        <div className="section-heading">
                            <span>OUR PLATFORM</span>

                            <h2>
                                Everything You Need to Manage Your WiFi Business
                            </h2>

                            <p>
                                Powerful tools designed to simplify your
                                internet business operations.
                            </p>
                        </div>

                        <div className="features-grid">
                            {features.map((feature, index) => (
                                <div className="feature-card" key={index}>
                                    <div className="feature-icon">
                                        {feature.icon}
                                    </div>

                                    <h3>{feature.title}</h3>
                                    <p>{feature.description}</p>
                                </div>
                            ))}
                        </div>
                    </div>
                </section>

                {/* PRICING */}
                <section className="welcome-about" id="about">
                    <div className="welcome-section-container">
                        <div className="section-heading">
                            <span>NACPASI SUBSCRIPTIONS</span>

                            <h2>
                                Choose the Right Plan for Your Business
                            </h2>

                            <p>
                                Flexible subscription plans designed to help
                                your WiFi business grow. Choose the plan that
                                matches your operations.
                            </p>
                        </div>

                        <div className="subscription-plans-grid">
                            {pricingPlans.map((plan, index) => {
                                const isCustom = plan.code === 'custom';

                                return (
                                    <div
                                        className={`subscription-plan ${
                                            index === 1 ? 'plan-featured' : ''
                                        } ${
                                            isCustom ? 'custom-plan-card' : ''
                                        }`}
                                        key={plan.id}
                                    >
                                        {index === 1 && (
                                            <div className="plan-popular-badge">
                                                MOST POPULAR
                                            </div>
                                        )}

                                        {isCustom && (
                                            <div className="custom-plan-badge">
                                                TAILORED SOLUTION
                                            </div>
                                        )}

                                        <div className="plan-top">
                                            <div>
                                                <h4>{plan.name}</h4>

                                                <span>
                                                    {plan.description ||
                                                        'A flexible plan for your WiFi business.'}
                                                </span>
                                            </div>
                                        </div>

                                        <div className="plan-price">
                                            {isCustom ? (
                                                <strong>CONTACT US</strong>
                                            ) : (
                                                <strong>
                                                    {formatPrice(
                                                        plan.price_monthly,
                                                        plan.currency
                                                    )}
                                                </strong>
                                            )}

                                            <span>
                                                {isCustom
                                                    ? 'Custom pricing'
                                                    : 'Per month'}
                                            </span>

                                            {!isCustom && (
                                                <div className="plan-annual-price">
                                                    Annual:{' '}
                                                    {formatPrice(
                                                        plan.price_annual,
                                                        plan.currency
                                                    )}
                                                </div>
                                            )}
                                        </div>

                                        <div className="plan-divider"></div>

                                        <ul>
                                            {!isCustom && (
                                                <>
                                                    <li>
                                                        <span>✓</span>
                                                        Maximum{' '}
                                                        {formatLimit(plan.max_sites)}{' '}
                                                        sites
                                                    </li>

                                                    <li>
                                                        <span>✓</span>
                                                        Maximum{' '}
                                                        {formatLimit(plan.max_users)}{' '}
                                                        users
                                                    </li>

                                                    <li>
                                                        <span>✓</span>
                                                        Maximum{' '}
                                                        {formatLimit(plan.max_devices)}{' '}
                                                        devices
                                                    </li>
                                                </>
                                            )}

                                            {(Array.isArray(plan.features)
                                                ? plan.features
                                                : []
                                            ).map((feature, featureIndex) => (
                                                <li
                                                    key={`${plan.id}-${featureIndex}`}
                                                >
                                                    <span>✓</span>
                                                    {feature}
                                                </li>
                                            ))}
                                        </ul>

                                        {isCustom ? (
                                            <div className="custom-plan-actions">
                                                <a
                                                    href={whatsappUrl}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="plan-select-button custom-whatsapp-button"
                                                >
                                                    Get a Custom Quote →
                                                </a>

                                                <a
                                                    href="mailto:admin@nacpasi.co.tz?subject=Custom%20Plan%20Quotation"
                                                    className="custom-email-link"
                                                >
                                                    ✉ Email Us
                                                </a>
                                            </div>
                                        ) : (
                                            canRegister && (
                                                <Link
                                                    href="/register"
                                                    className="plan-select-button"
                                                >
                                                    Get Started →
                                                </Link>
                                            )
                                        )}
                                    </div>
                                );
                            })}
                        </div>

                        <div className="plans-footer">
                            <span>⌁</span>
                            <p>
                                NACPASI Connect · Connect. Manage. Grow.
                            </p>
                        </div>
                    </div>
                </section>

                {/* CTA */}
                <section className="welcome-cta" id="contact">
                    <div className="cta-content">
                        <span>READY TO GET STARTED?</span>

                        <h2>
                            Take Your WiFi Business
                            <br />
                            to the Next Level.
                        </h2>

                        <p>
                            Simplify your hotspot operations with NACPASI
                            Connect.
                        </p>

                        <div className="cta-actions">
                            {canRegister && (
                                <Link
                                    href="/register"
                                    className="cta-primary"
                                >
                                    Create Your Account →
                                </Link>
                            )}

                            {canLogin && (
                                <Link href="/login" className="cta-secondary">
                                    Sign In
                                </Link>
                            )}

                            <Link
                                href={portalUrl}
                                className="cta-portal"
                            >
                                📶 Explore WiFi Portal
                            </Link>
                        </div>
                    </div>
                </section>

                {/* FOOTER */}
                <footer className="welcome-footer">
                    <div className="footer-container">
                        <div className="footer-brand">
                            <img
                                src="/images/logo.png"
                                alt="NACPASI Connect"
                            />

                            <div>
                                <strong>NACPASI Connect</strong>
                                <span>Smart WiFi Management Platform</span>
                            </div>
                        </div>

                        <p>
                            © {new Date().getFullYear()} NACPASI Connect.
                            All rights reserved.
                        </p>

                        <div className="footer-links">
                            <Link href={portalUrl}>
                                📶 WiFi Portal
                            </Link>

                            {canLogin && (
                                <Link href="/login">Sign In</Link>
                            )}
                        </div>

                        <div className="footer-powered">
                            Powered by <strong>NAC Technologies</strong>
                        </div>
                    </div>
                </footer>
            </div>
        </>
    );
}
