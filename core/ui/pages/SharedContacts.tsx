import { Lock } from 'lucide-react';
import { EmptyState } from '../components/ui';
import { useCapabilities } from '../lib/app-context';

export function SharedContacts() {
  const capabilities = useCapabilities();
  if (!capabilities.sharedContacts) {
    return (
      <div className="page-stack">
        <div className="card">
          <EmptyState
            icon={<Lock size={28} />}
            title="Shared Contacts is not available on this web form"
            description="Use the Node app or portable app to open the Google Workspace Shared Contacts Manager."
          />
        </div>
      </div>
    );
  }
  return (
    <div className="shared-contacts-page">
      <iframe
        className="shared-contacts-frame"
        src="/shared-contacts/index.html?v=11"
        title="Google Workspace Shared Contacts Manager"
      />
    </div>
  );
}
