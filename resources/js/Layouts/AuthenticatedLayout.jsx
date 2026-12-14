
import { Link, usePage } from '@inertiajs/react';
import { useState, useEffect, useRef } from 'react';
import './AuthenticatedLayout.css';

export default function AuthenticatedLayout({ children }) {
    const {
        auth,
        url = '',
        platformSettings = {},
    } = usePage().props;

    const user = auth?.user;

    const platformName =
        platformSettings.platform_name || 'NACPASI';

    const platformTagline =
        platformSettings.platform_tagline || 'Connect. Manage. Grow.';

    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [userMenuOpen, setUserMenuOpen] = useState(false);

    const userMenuRef = useRef(null);

    // =========================================
    // USER ROLES & PERMISSIONS
    // =========================================

    const userRoles = Array.isArray(user?.roles)
        ? user.roles
        : [];

    const userPermissions = Array.isArray(user?.permissions)
        ? user.permissions
        : [];

    const isSuperAdmin = userRoles.includes('super_admin');

    const can = (permission) =>
        isSuperAdmin || userPermissions.includes(permission);

    const canAny = (...permissions) =>
        isSuperAdmin || permissions.some((permission) =>
            userPermissions.includes(permission)
        );

    const canViewRoles = canAny(
        'platform.roles.view',
        'platform.roles.manage'
    );

    const canViewPermissions = canAny(
        'platform.permissions.view',
        'platform.permissions.manage'
    );

    const canViewUsers = canAny(
        'platform.users.view',
        'platform.users.manage'
    );

    const canViewSettings = canAny(
        'platform.settings.view',
        'platform.settings.manage'
    );

    // =========================================
    // USER ROLE DISPLAY
    // =========================================

    const userRole = userRoles.includes('super_admin')
        ? 'Super Administrator'
        : userRoles.includes('admin')
            ? 'Administrator'
            : userRoles.some((role) =>
                ['organization_manager', 'org_manager'].includes(role)
            )
                ? 'Organization Manager'
                : userRoles.includes('site_manager')
                    ? 'Site Manager'
                    : userRoles.includes('support_agent')
                        ? 'Support Agent'
                        : userRoles.includes('accountant')
                            ? 'Accountant'
                            : userRoles.length > 0
                                ? userRoles[0]
                                    .replaceAll('_', ' ')
                                    .replace(/\b\w/g, (char) =>
                                        char.toUpperCase()
                                    )
                                : 'Platform User';

    // =========================================
    // USER AVATAR INITIALS
    // =========================================

    const userInitials = (user?.name || 'Administrator')
        .trim()
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('') || 'A';

    // =========================================
    // URL NORMALIZATION
    // =========================================

    const currentPath = (() => {
        const path = url.split('?')[0].split('#')[0];

        return path.replace(/\/+$/, '') || '/';
    })();

    const isActive = (href) => {
        if (!href || href === '#') {
            return false;
        }

        const targetPath = href.split('?')[0].split('#')[0]
            .replace(/\/+$/, '') || '/';

        if (targetPath === '/dashboard') {
            return currentPath === '/dashboard';
        }

        return (
            currentPath === targetPath ||
            currentPath.startsWith(`${targetPath}/`)
        );
    };

    // =========================================
    // ACCOUNT MENU OUTSIDE CLICK & ESCAPE
    // =========================================

    useEffect(() => {
        const handleOutsideClick = (event) => {
            if (
                userMenuRef.current &&
                !userMenuRef.current.contains(event.target)
            ) {
                setUserMenuOpen(false);
            }
        };

        const handleEscape = (event) => {
            if (event.key === 'Escape') {
                setUserMenuOpen(false);
                setSidebarOpen(false);
            }
        };

        document.addEventListener('mousedown', handleOutsideClick);
        document.addEventListener('touchstart', handleOutsideClick);
        document.addEventListener('keydown', handleEscape);

        return () => {
            document.removeEventListener('mousedown', handleOutsideClick);
            document.removeEventListener('touchstart', handleOutsideClick);
            document.removeEventListener('keydown', handleEscape);
        };
    }, []);

    // =========================================
    // ACCOUNT MENU ITEMS
    // =========================================

    const accountMenuItems = [
        {
            label: 'My Profile',
            description: 'Personal information',
            icon: '👤',
            href: '/profile',
        },
        {
            label: 'Change Password',
            description: 'Update your password',
            icon: '🔒',
            href: '/profile#password',
        },
        ...(canViewSettings
            ? [{
                label: 'Account Settings',
                description: 'Platform configuration',
                icon: '⚙️',
                href: '/settings',
            }]
            : []),
    ];

    // =========================================
    // MAIN SIDEBAR MENU
    // =========================================

    const menuGroups = [
        {
            title: 'PLATFORM',
            items: [
                {
                    label: 'Dashboard',
                    icon: '▦',
                    href: '/dashboard',
                },
                ...(can('network.management.view')
                    ? [
                        {
                            label: 'SMS',
                            icon: '💬',
                            href: '/network-management/sms',
                        },
                        {
                            label: 'Online Users',
                            icon: '👥',
                            href: '/network-management/online-users',
                        },
                    ]
                    : []),
                ...(can('platform.organizations.view')
                    ? [{
                        label: 'Organizations',
                        icon: '🏢',
                        href: '/organizations',
                    }]
                    : []),
                ...(can('platform.sites.view')
                    ? [{
                        label: 'Sites',
                        icon: '📍',
                        href: '/sites',
                    }]
                    : []),
                ...(can('platform.packages.view')
                    ? [{
                        label: 'WiFi Packages',
                        icon: '📶',
                        href: '/packages',
                    }]
                    : []),
                ...(can('platform.wifi_access.view')
                    ? [{
                        label: 'WiFi Access',
                        icon: '📡',
                        href: '/wifi-networks',
                    }]
                    : []),
                ...(can('platform.qr_codes.view')
                    ? [{
                        label: 'QR Code Management',
                        icon: '▦',
                        href: '/qr-codes',
                    }]
                    : []),
                ...(can('platform.customers.view')
                    ? [{
                        label: 'Customers',
                        icon: '👥',
                        href: '/customers',
                    }]
                    : []),
            ],
        },

        // HARDWARE MANAGEMENT

        ...(can('hardware.dashboard.view')
            ? [{
                title: 'HARDWARE MANAGEMENT',
                items: [
                    {
                        label: 'Hardware Dashboard',
                        icon: '🖥️',
                        href: '/hardware',
                    },
                    ...(can('hardware.products.view')
                        ? [{
                            label: 'Products Catalogue',
                            icon: '📦',
                            href: '/hardware/products',
                        }]
                        : []),
                    ...(can('hardware.inventory.view')
                        ? [{
                            label: 'Device Asset Tracking',
                            icon: '🔖',
                            href: '/hardware/assets',
                        }]
                        : []),
                ],
            }]
            : []),

        // NETWORK MANAGEMENT

        ...(can('network.management.view')
            ? [{
                title: 'NETWORK MANAGEMENT',
                items: [
                    {
                        label: 'Hotspot',
                        icon: '📶',
                        href: '/network-management/hotspot',
                    },
                    {
                        label: 'Network Technologies',
                        icon: '🌐',
                        href: '/network-technologies',
                    },
                    {
                        label: 'MikroTik Management',
                        icon: 'router',
                        href: '/network-integrations/mikrotik',
                    },
                    {
                        label: 'RouterOS Agent',
                        icon: '🤖',
                        href: '/network-management/routeros-agent',
                    },
                    {
                        label: 'Captive Portal Sessions',
                        icon: '📡',
                        href: '/captive-portal-sessions',
                    },
                ],
            }]
            : []),

        // ADVERTISEMENT MANAGEMENT

        ...(canAny(
            'advertising.view',
            'advertising.manage',
            'advertising.review',
            'advertising.approve',
            'advertising.publish',
            'advertising.submit'
        )
            ? [{
                title: 'MATANGAZO',
                items: [
                    ...(can('advertising.view')
                        ? [{
                            label: 'Usimamizi wa Matangazo',
                            icon: '📢',
                            href: '/advertisements',
                        }]
                        : []),
                    ...(can('advertising.submit')
                        ? [{
                            label: 'Tengeneza Tangazo',
                            icon: '➕',
                            href: '/advertisements/create',
                        }]
                        : []),
                ],
            }]
            : []),

        // VOUCHER MANAGEMENT

        ...(canAny(
            'voucher.management.view',
            'voucher.management.manage',
            'voucher.agents.view',
            'voucher.agents.manage',
            'voucher.reports.view'
        )
            ? [{
                title: 'VOUCHER MANAGEMENT',
                items: [
                    ...(isSuperAdmin
                        ? [{
                            label: 'Voucher Dashboard',
                            icon: '📊',
                            href: '/vouchers/dashboard',
                        }]
                        : []),
                    ...(canAny(
                        'voucher.management.view',
                        'voucher.management.manage'
                    )
                        ? [{
                            label: 'Voucher Batches',
                            icon: '🎟️',
                            href: '/vouchers/batches',
                        }]
                        : []),
                    ...(canAny(
                        'voucher.agents.view',
                        'voucher.agents.manage'
                    )
                        ? [
                            {
                                label: 'Voucher Agents',
                                icon: '👥',
                                href: '/vouchers/agents',
                            },
                            {
                                label: 'Agent Purchases',
                                icon: '🧾',
                                href: '/vouchers/purchases',
                            },
                        ]
                        : []),
                    ...(can('voucher.reports.view')
                        ? [{
                            label: 'Voucher Reports',
                            icon: '📊',
                            href: '/vouchers/reports',
                        }]
                        : []),
                ],
            }]
            : []),

        // AGENT PORTAL

        ...(!isSuperAdmin && can('voucher.agent.dashboard')
            ? [{
                title: 'AGENT PORTAL',
                items: [
                    {
                        label: 'My Voucher Dashboard',
                        icon: '🎫',
                        href: '/voucher-agent',
                    },
                ],
            }]
            : []),

        // SAAS MANAGEMENT

        ...(canAny(
            'platform.saas_plans.view',
            'platform.subscriptions.view',
            'platform.payments.view'
        )
            ? [{
                title: 'SAAS MANAGEMENT',
                items: [
                    ...(can('platform.saas_plans.view')
                        ? [{
                            label: 'SaaS Plans',
                            icon: '📦',
                            href: '/saas-plans',
                        }]
                        : []),
                    ...(can('platform.subscriptions.view')
                        ? [{
                            label: 'Subscriptions',
                            icon: '🔄',
                            href: '/subscriptions',
                        }]
                        : []),
                    ...(can('platform.payments.view')
                        ? [{
                            label: 'SaaS Payments',
                            icon: '💳',
                            href: '/saas-payments',
                        }]
                        : []),
                ],
            }]
            : []),

        // FINANCE & PAYMENTS

        ...(can('platform.payments.view')
            ? [{
                title: 'FINANCE & PAYMENTS',
                items: [
                    {
                        label: 'FastLipa Collections',
                        icon: '💰',
                        href: '/finance/fastlipa/collections',
                    },
                ],
            }]
            : []),

        // REPORTS & ANALYTICS

        ...(can('platform.reports.view')
            ? [{
                title: 'REPORTS & ANALYTICS',
                items: [
                    {
                        label: 'Reports Dashboard',
                        icon: '📈',
                        href: '/reports',
                    },
                ],
            }]
            : []),
    ].filter((group) => group.items.length > 0);

    // =========================================
    // SETTINGS SUBMENU
    // =========================================

    const settingsItems = [
        ...(canViewRoles
            ? [{
                label: 'Roles & Permissions',
                icon: '🛡️',
                href: '/roles',
            }]
            : []),
        ...(canViewPermissions
            ? [{
                label: 'Permissions Management',
                icon: '🔐',
                href: '/permissions',
            }]
            : []),
        ...(canViewUsers
            ? [{
                label: 'User Management',
                icon: '👥',
                href: '/users',
            }]
            : []),
        ...(canViewSettings
            ? [
                {
                    label: 'Platform Settings',
                    icon: '⚙️',
                    href: '/settings',
                },
                {
                    label: 'Email Configuration',
                    icon: '✉️',
                    href: '/settings/email',
                },
            ]
            : []),
    ];

    // =========================================
    // AUTOMATIC SETTINGS EXPANSION
    // =========================================

    const settingsActive = settingsItems.some((item) =>
        isActive(item.href)
    );

    useEffect(() => {
        if (settingsActive) {
            setSettingsOpen(true);
        }
    }, [settingsActive]);

    // =========================================
    // NAVIGATION HANDLERS
    // =========================================

    const closeMobileSidebar = () => {
        setSidebarOpen(false);
    };

    const toggleSidebar = () => {
        setSidebarCollapsed((previous) => !previous);
        setSettingsOpen(false);
    };

    // =========================================
    // RENDER
    // =========================================

    return (
        <div className="nac-layout">

            {/* MOBILE OVERLAY */}

            {sidebarOpen && (
                <button
                    type="button"
                    className="sidebar-overlay"
                    onClick={closeMobileSidebar}
                    aria-label="Close navigation"
                />
            )}

            {/* SIDEBAR */}

            <aside
                id="nac-sidebar"
                className={`nac-sidebar ${
                    sidebarCollapsed ? 'collapsed' : ''
                } ${sidebarOpen ? 'mobile-open' : ''}`}
                aria-label="Main navigation"
            >

                {/* BRAND */}

                <div className="sidebar-brand">

                    <Link
                        href="/dashboard"
                        className="brand-logo-link"
                        title="NACPASI Dashboard"
                        onClick={closeMobileSidebar}
                    >
                        <img
                            src={
                                sidebarCollapsed
                                    ? '/images/nacpasi-bird-mark.png'
                                    : '/images/logo.png'
                            }
                            alt="NACPASI"
                            className={
                                sidebarCollapsed
                                    ? 'brand-logo brand-logo-icon'
                                    : 'brand-logo brand-logo-full'
                            }
                        />
                    </Link>

                    <button
                        type="button"
                        className="sidebar-close"
                        onClick={closeMobileSidebar}
                        aria-label="Close sidebar"
                    >
                        ×
                    </button>
                </div>

                {/* NAVIGATION */}

                <nav className="sidebar-menu">

                    {menuGroups.map((group) => (
                        <div
                            className="menu-group"
                            key={group.title}
                        >

                            {!sidebarCollapsed && (
                                <div className="menu-group-title">
                                    {group.title}
                                </div>
                            )}

                            {group.items.map((item) => {
                                const active = isActive(item.href);

                                if (item.disabled) {
                                    return (
                                        <div
                                            key={item.label}
                                            className="sidebar-link disabled"
                                            title={
                                                sidebarCollapsed
                                                    ? `${item.label} - Coming Soon`
                                                    : undefined
                                            }
                                            aria-disabled="true"
                                        >
                                            <span className="menu-icon">
                                                {item.icon}
                                            </span>

                                            {!sidebarCollapsed && (
                                                <>
                                                    <span>{item.label}</span>
                                                    {item.comingSoon && (
                                                        <small className="coming-soon">
                                                            Soon
                                                        </small>
                                                    )}
                                                </>
                                            )}
                                        </div>
                                    );
                                }

                                return (
                                    <Link
                                        key={item.label}
                                        href={item.href}
                                        onClick={closeMobileSidebar}
                                        className={`sidebar-link ${
                                            active ? 'active' : ''
                                        }`}
                                        title={
                                            sidebarCollapsed
                                                ? item.label
                                                : undefined
                                        }
                                        aria-current={
                                            active ? 'page' : undefined
                                        }
                                    >
                                        <span className="menu-icon">
                                            {item.icon === 'router' ? (
                                                <svg
                                                    className="mikrotik-router-icon"
                                                    width="21"
                                                    height="21"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="#C0C0C0"
                                                    strokeWidth="2"
                                                    strokeLinecap="round"
                                                    strokeLinejoin="round"
                                                    aria-hidden="true"
                                                >
                                                    <rect x="3" y="8" width="18" height="11" rx="2" />
                                                    <path d="M7 8V5m10 3V5M7 13h.01M11 13h.01M15 13h.01M19 13h.01M8 19v2m8-2v2M12 19v2" />
                                                </svg>
                                            ) : item.icon}
                                        </span>

                                        {!sidebarCollapsed && (
                                            <span>{item.label}</span>
                                        )}
                                    </Link>
                                );
                            })}
                        </div>
                    ))}

                    {/* SETTINGS */}

                    {settingsItems.length > 0 && (
                        <div className="menu-group settings-menu-group">

                            {!sidebarCollapsed && (
                                <div className="menu-group-title">
                                    SETTINGS
                                </div>
                            )}

                            <button
                                type="button"
                                className={`sidebar-link settings-toggle ${
                                    settingsActive ? 'active' : ''
                                }`}
                                onClick={() => {
                                    if (sidebarCollapsed) {
                                        setSidebarCollapsed(false);
                                        setSettingsOpen(true);
                                    } else {
                                        setSettingsOpen((previous) => !previous);
                                    }
                                }}
                                title={
                                    sidebarCollapsed
                                        ? 'Settings'
                                        : undefined
                                }
                                aria-expanded={settingsOpen}
                            >
                                <span className="menu-icon">⚙</span>

                                {!sidebarCollapsed && (
                                    <>
                                        <span>Settings</span>

                                        <span className="settings-chevron">
                                            {settingsOpen ? '▴' : '▾'}
                                        </span>
                                    </>
                                )}
                            </button>

                            {settingsOpen && !sidebarCollapsed && (
                                <div className="settings-submenu">
                                    {settingsItems.map((item) => {
                                        const active = isActive(item.href);

                                        return (
                                            <Link
                                                key={item.href}
                                                href={item.href}
                                                onClick={closeMobileSidebar}
                                                className={`settings-submenu-link ${
                                                    active ? 'active' : ''
                                                }`}
                                                aria-current={
                                                    active ? 'page' : undefined
                                                }
                                            >
                                                <span>{item.icon}</span>
                                                <span>{item.label}</span>
                                            </Link>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    )}
                </nav>

                {/* SIDEBAR BOTTOM */}

                <div className="sidebar-bottom">

                    <div className="sidebar-user">

                        <div className="user-avatar">
                            {userInitials}
                        </div>

                        {!sidebarCollapsed && (
                            <div className="user-info">
                                <strong>
                                    {user?.name || 'Administrator'}
                                </strong>
                                <span>{userRole}</span>
                            </div>
                        )}
                    </div>

                    {!sidebarCollapsed && (
                        <Link
                            href="/profile"
                            className="sidebar-profile"
                            onClick={closeMobileSidebar}
                        >
                            My Account
                        </Link>
                    )}

                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        className="sidebar-logout"
                        onClick={closeMobileSidebar}
                    >
                        <span>↪</span>

                        {!sidebarCollapsed && (
                            <span>Sign Out</span>
                        )}
                    </Link>
                </div>
            </aside>

            {/* MAIN CONTENT */}

            <div className="nac-main">

                {/* HEADER */}

                <header className="nac-header">

                    <div className="header-left">

                        <button
                            type="button"
                            className="mobile-menu-button"
                            onClick={() => setSidebarOpen(true)}
                            aria-label="Open sidebar"
                            aria-controls="nac-sidebar"
                            aria-expanded={sidebarOpen}
                        >
                            ☰
                        </button>

                        <button
                            type="button"
                            className="collapse-button"
                            onClick={toggleSidebar}
                            title="Toggle sidebar"
                            aria-label="Toggle sidebar"
                            aria-pressed={sidebarCollapsed}
                        >
                            ☰
                        </button>

                        <div className="header-title">
                            <strong>Platform Administration</strong>
                            <span>
                                {platformTagline}
                            </span>
                        </div>
                    </div>

                    {/* HEADER RIGHT */}

                    <div className="header-right">

                        <div className="header-status">
                            <span className="status-dot"></span>
                            <span>Platform Online</span>
                        </div>

                        <div
                            className="header-account"
                            ref={userMenuRef}
                        >

                            {/* ACCOUNT TRIGGER */}

                            <button
                                type="button"
                                className={`header-account-trigger ${
                                    userMenuOpen ? 'active' : ''
                                }`}
                                onClick={() =>
                                    setUserMenuOpen((previous) => !previous)
                                }
                                aria-expanded={userMenuOpen}
                                aria-haspopup="menu"
                                aria-label="Open user account menu"
                            >
                                <div className="header-avatar">
                                    {userInitials}
                                </div>

                                <div className="header-account-info">
                                    <strong>
                                        {user?.name || 'Administrator'}
                                    </strong>
                                    <span>{userRole}</span>
                                </div>

                                <span
                                    className={`account-chevron ${
                                        userMenuOpen ? 'rotated' : ''
                                    }`}
                                >
                                    ▾
                                </span>
                            </button>

                            {/* ACCOUNT DROPDOWN */}

                            {userMenuOpen && (
                                <div
                                    className="account-dropdown"
                                    role="menu"
                                >

                                    <div className="account-dropdown-header">

                                        <div className="account-dropdown-avatar">
                                            {userInitials}
                                        </div>

                                        <div className="account-dropdown-identity">

                                            <strong>
                                                {user?.name || 'Administrator'}
                                            </strong>

                                            <span>
                                                {user?.email || ''}
                                            </span>

                                            <span className="account-role-badge">
                                                {userRole}
                                            </span>
                                        </div>
                                    </div>

                                    <div className="account-dropdown-divider" />

                                    <div className="account-dropdown-label">
                                        MY ACCOUNT
                                    </div>

                                    <div className="account-dropdown-links">

                                        {accountMenuItems.map((item) => (
                                            <Link
                                                key={item.href}
                                                href={item.href}
                                                className="account-dropdown-link"
                                                role="menuitem"
                                                onClick={() =>
                                                    setUserMenuOpen(false)
                                                }
                                            >
                                                <span className="account-menu-icon">
                                                    {item.icon}
                                                </span>

                                                <span className="account-menu-text">
                                                    <strong>
                                                        {item.label}
                                                    </strong>

                                                    <small>
                                                        {item.description}
                                                    </small>
                                                </span>

                                                <span className="account-menu-arrow">
                                                    ›
                                                </span>
                                            </Link>
                                        ))}
                                    </div>

                                    <div className="account-dropdown-divider" />

                                    <div className="account-dropdown-footer">

                                        <Link
                                            href="/logout"
                                            method="post"
                                            as="button"
                                            className="account-logout-button"
                                            role="menuitem"
                                            onClick={() =>
                                                setUserMenuOpen(false)
                                            }
                                        >
                                            <span>↪</span>
                                            <span>Sign Out</span>
                                        </Link>
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>
                </header>

                {/* PAGE CONTENT */}

                <main className="nac-content">
                    {children}
                </main>

                {/* FOOTER */}

                <footer className="nac-footer">
                    <span>
                        © {new Date().getFullYear()} {platformName}
                    </span>

                    <span>
                        Powered by NAC Technologies
                    </span>
                </footer>
            </div>
        </div>
    );
}
