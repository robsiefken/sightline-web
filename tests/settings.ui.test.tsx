import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { ALL_PERMISSIONS, type AuthUser } from '../core/model/auth';
import { FULL_CAPABILITIES, type AppCapabilities } from '../core/model/capabilities';
import { AppActionsContext, CapabilitiesContext } from '../core/ui/lib/app-context';
import { Settings } from '../core/ui/pages/Settings';
import { apiGet } from '../core/ui/lib/api';

vi.mock('../core/ui/lib/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../core/ui/lib/api')>();
  return { ...actual, apiGet: vi.fn() };
});

const PHP_CAPABILITIES: AppCapabilities = { ...FULL_CAPABILITIES, form: 'php' };

const status = {
  currentVersion: '1.3.0',
  latestVersion: '1.4.0',
  updateAvailable: true,
  releaseName: 'Sightline Web 1.4.0',
  releaseUrl: 'https://github.com/robsiefken/sightline-web/releases/tag/v1.4.0',
  downloadUrl: 'https://github.com/robsiefken/sightline-web/releases/download/v1.4.0/sightline-web-1.4.0.zip',
  publishedAt: '2026-12-30T00:00:00.000Z',
  notes: 'Test release',
  repo: 'robsiefken/sightline-web',
  checkedAt: '2026-12-31T00:00:00.000Z',
  intervalDays: 7,
};

const phpTabs = [
  { key: 'updates', label: 'Updates' },
  { key: 'sync', label: 'Remote sites' },
  { key: 'site', label: 'Sites' },
  { key: 'person', label: 'People' },
  { key: 'department', label: 'Departments' },
  { key: 'manufacturer', label: 'Manufacturers' },
  { key: 'deviceType', label: 'Device types' },
];

function mockGet() {
  vi.mocked(apiGet).mockImplementation(((path: string) => {
    if (path === '/api/updates/status') return Promise.resolve(status);
    if (path === '/api/agents') return Promise.resolve({ items: [] });
    if (path === '/api/sites') return Promise.resolve({ items: [{ id: 'site_1', name: 'Denver HQ', assetCount: 2 }] });
    if (path === '/api/people') return Promise.resolve({ items: [] });
    if (path === '/api/departments') return Promise.resolve({ items: [] });
    if (path === '/api/manufacturers') return Promise.resolve({ items: [] });
    if (path === '/api/device-types') return Promise.resolve({ items: [] });
    return Promise.reject(new Error(`Unexpected GET ${path}`));
  }) as never);
}

const user: AuthUser = {
  id: 'usr_1',
  username: 'admin@example.com',
  displayName: 'Administrator',
  roleId: 'role_admin',
  roleName: 'Super Admin',
  permissions: ALL_PERMISSIONS,
  theme: 'dark',
};

function makeActions(can: (permission: string) => boolean) {
  return {
    openScan: vi.fn(),
    toast: vi.fn(),
    refreshTick: 0,
    bumpRefresh: vi.fn(),
    user,
    can: can as never,
    setTheme: vi.fn(async () => undefined),
    logout: vi.fn(async () => undefined),
  };
}

function LocationProbe() {
  const location = useLocation();
  return <div data-testid="settings-location">{location.pathname + location.search}</div>;
}

function renderPhpSettings(initialEntry = '/settings', canManage = true) {
  render(
    <AppActionsContext.Provider value={makeActions((permission) => canManage || permission !== 'users.manage')}>
      <CapabilitiesContext.Provider value={PHP_CAPABILITIES}>
        <MemoryRouter initialEntries={[initialEntry]}>
          <Settings />
          <LocationProbe />
        </MemoryRouter>
      </CapabilitiesContext.Provider>
    </AppActionsContext.Provider>,
  );
}

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('PHP Settings', () => {
  it('shows the Remote sites tab and one section at a time', async () => {
    mockGet();
    renderPhpSettings('/settings?tab=updates');

    await screen.findByRole('heading', { level: 2, name: 'Updates' });
    const tablist = screen.getByRole('tablist', { name: 'Settings sections' });
    expect(within(tablist).getAllByRole('tab')).toHaveLength(7);
    expect(within(tablist).getByRole('tab', { name: 'Remote sites' })).toBeTruthy();
    expect(within(tablist).queryByRole('tab', { name: 'Web sync' })).toBeNull();
    const updateLink = await screen.findByRole('link', { name: /Update now/i });
    expect(updateLink.getAttribute('href')).toBe('/update.php');

    for (const tab of phpTabs) {
      if (tab.key !== 'updates') fireEvent.click(within(tablist).getByRole('tab', { name: tab.label }));
      await screen.findByRole('heading', { level: 2, name: tab.label });

      expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent?.trim())).toEqual([tab.label]);
      expect(within(tablist).getAllByRole('tab').filter((item) => item.getAttribute('aria-selected') === 'true').map((item) => item.textContent?.trim())).toEqual([tab.label]);
      expect(screen.getByTestId('settings-location').textContent).toBe(`/settings?tab=${tab.key}`);

      if (tab.key === 'sync') {
        expect(await screen.findByText(/The Windows portable app is the site agent/)).toBeTruthy();
        expect(screen.queryByText(/Optional link to the PHP web version/)).toBeNull();
      }
    }
  });

  it('shows only Remote sites when the user cannot manage the web', async () => {
    mockGet();
    renderPhpSettings('/settings?tab=site', false);

    expect(await screen.findByText(/These are the remote sites assigned to your account/)).toBeTruthy();
    expect(screen.queryByRole('tablist', { name: 'Settings sections' })).toBeNull();
    expect(screen.getByRole('heading', { level: 1, name: 'Remote sites' })).toBeTruthy();
    expect(screen.queryByText(/No sites yet\. Add a site above/)).toBeNull();
    expect(screen.getByText(/No remote sites are assigned to your account/)).toBeTruthy();
    expect(screen.getByTestId('settings-location').textContent).toBe('/settings?tab=site');
    expect(apiGet).toHaveBeenCalledWith('/api/agents');
    expect(apiGet).not.toHaveBeenCalledWith('/api/sites');
  });
});
