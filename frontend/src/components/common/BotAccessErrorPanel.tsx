import { useNavigate } from 'react-router';
import { ShieldAlert, SearchX } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { EmptyState } from './EmptyState';

interface BotAccessErrorPanelProps {
  status: number;
  /** 'page' centers inside the page column (vip/settings); 'screen' centers on the editor viewport */
  variant?: 'page' | 'screen';
}

// Shared 403/404 panel for bot-scoped pages: the account cannot open this bot
// (another owner's bot or a deleted one), so no page actions are shown.
export function BotAccessErrorPanel({ status, variant = 'page' }: BotAccessErrorPanelProps) {
  const navigate = useNavigate();
  const noPermission = status === 403;
  const panel = (
    <EmptyState
      icon={noPermission ? ShieldAlert : SearchX}
      size="lg"
      title={noPermission ? 'ไม่มีสิทธิ์เข้าถึงบอทนี้' : 'ไม่พบบอทนี้'}
      description={noPermission ? 'บัญชีนี้ไม่มีสิทธิ์เข้าถึงบอทนี้' : 'บอทนี้อาจถูกลบ หรือลิงก์ไม่ถูกต้อง'}
      action={<Button onClick={() => navigate('/bots')}>กลับไปหน้ารายการบอท</Button>}
    />
  );

  if (variant === 'screen') {
    return <div className="flex items-center justify-center h-dvh bg-background">{panel}</div>;
  }

  return (
    <div className="mx-auto max-w-3xl w-full">
      <div className="flex items-center justify-center min-h-[50vh]">{panel}</div>
    </div>
  );
}
