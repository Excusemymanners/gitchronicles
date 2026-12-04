export { format } from './format';
export function parse(text: string): Date {
    return new Date(text);
}
export class Calendar {
    next(date: Date): Date {
        return date;
    }
}
