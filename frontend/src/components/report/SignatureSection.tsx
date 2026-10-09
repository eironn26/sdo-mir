import { signatureUrl } from '../../api/client';
import type { SignatureEntry, SignatureRole } from '../../api/types';
import { formatDateTime } from '../../lib/format';

const ROLES: { role: SignatureRole; heading: string; fallback: string }[] = [
  { role: 'prepared', heading: 'Prepared by:', fallback: 'Position' },
  { role: 'noted', heading: 'Noted by:', fallback: 'CID Chief / ASDS' },
  { role: 'approved', heading: 'Approved:', fallback: 'Schools Division Superintendent' },
];

export function SignatureSection({ signatures }: { signatures: Record<SignatureRole, SignatureEntry> }) {
  return (
    <section className="signatures" aria-label="Signatures">
      {ROLES.map(({ role, heading, fallback }) => {
        const entry = signatures[role];
        return (
          <div key={role} className="signature-block">
            <p className="signature-heading">{heading}</p>
            <div className="signature-area">
              {entry.signature_id && <img src={signatureUrl(entry.signature_id)} alt={`Signature of ${entry.name}`} />}
            </div>
            <p className="signature-name">{entry.name ? entry.name.toUpperCase() : '\u00a0'}</p>
            <p className="signature-caption">Name &amp; Signature</p>
            <p className="signature-position">{entry.position ?? fallback}</p>
            <p className="signature-stamp">{entry.signed_at ? `Electronically signed ${formatDateTime(entry.signed_at)}` : 'Pending'}</p>
          </div>
        );
      })}
    </section>
  );
}
