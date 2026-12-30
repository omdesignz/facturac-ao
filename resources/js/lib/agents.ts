export interface AgentPermission {
    value: string;
    label: string;
    detail: string;
    mode: 'read' | 'review' | 'draft';
}

export interface AgentCompany {
    name: string;
    nif: string;
}

const time = new Intl.DateTimeFormat('pt-PT', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Africa/Luanda',
});

export function agentDate(value: string): string {
    return time.format(new Date(value));
}
