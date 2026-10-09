import { pdfUrl } from '../api/client';

export async function printReport(reportId: string) {
  const response = await fetch(pdfUrl(reportId), { credentials: 'same-origin' });
  if (!response.ok) throw new Error('Unable to prepare the report for printing.');
  const url = URL.createObjectURL(await response.blob());
  const frame = document.createElement('iframe');
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
  frame.src = url;
  frame.onload = () => {
    frame.contentWindow?.focus();
    frame.contentWindow?.print();
    window.setTimeout(() => {
      frame.remove();
      URL.revokeObjectURL(url);
    }, 60000);
  };
  document.body.appendChild(frame);
}

export const downloadReport = (reportId: string) => {
  const link = document.createElement('a');
  link.href = pdfUrl(reportId, true);
  link.rel = 'noopener';
  document.body.appendChild(link);
  link.click();
  link.remove();
};
