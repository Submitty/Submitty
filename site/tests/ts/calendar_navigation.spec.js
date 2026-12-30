/* global require, loadCalendar */
import { readFileSync } from 'node:fs';
import * as luxon from 'luxon';

beforeAll(() => {
    global.luxon = luxon;
    global.Cookies = { set: jest.fn() };
    global.instructor_courses = [];
    global.is_superuser = false;
    global.curr_year = 2026;
    global.curr_month = 1;
    global.curr_day = 31;

    // Load the classic script as the calendar page does.
    const script = document.createElement('script');
    script.textContent = readFileSync(require.resolve('../../public/js/calendar.js'), 'utf8');
    document.head.appendChild(script);
});

beforeEach(() => {
    global.Cookies.set.mockClear();
    global.gradeables_by_date = {};
    global.global_items_by_date = {};
    document.body.innerHTML = '<div id="full-calendar"></div>';
});

function shownDates() {
    return Array.from(document.querySelectorAll('[id^="cell-"]'), (cell) => cell.id.replace('cell-', ''));
}

describe('loadCalendar', () => {
    test.each([
        ['one_week', 2, 2026, 31, 28, '2026-02-22', '2026-02-28'],
        ['one_week', 2, 2028, 31, 29, '2028-02-27', '2028-03-04'],
        ['two_week', 4, 2026, 31, 30, '2026-04-26', '2026-05-09'],
        ['one_week', 1, 2026, 31, 31, '2026-01-25', '2026-01-31'],
        ['one_week', 2, 2026, 10, 10, '2026-02-08', '2026-02-14'],
    ])('%s view of month %i/%i with day %i uses day %i', (type, month, year, day, expected_day, first, last) => {
        loadCalendar(month, year, day, type);

        const dates = shownDates();
        expect(dates[0]).toBe(first);
        expect(dates[dates.length - 1]).toBe(last);
        expect(global.Cookies.set).toHaveBeenCalledWith('calendar_day', expected_day);
    });
});
