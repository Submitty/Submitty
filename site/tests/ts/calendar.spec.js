/* global require */
import { readFileSync } from 'node:fs';
import * as luxon from 'luxon';

beforeAll(() => {
    global.luxon = luxon;
    global.Cookies = { set: jest.fn() };
    global.instructor_courses = [];
    global.is_superuser = false;

    // Load the classic script as the calendar page does.
    const script = document.createElement('script');
    script.textContent = readFileSync(require.resolve('../../public/js/calendar.js'), 'utf8');
    document.head.appendChild(script);
});

describe.each(['month', 'one_week', 'two_week'])('%s calendar', (view) => {
    test.each([
        ['2026-12-31', '2027-01-01', '1-1'],
        ['2027-01-01', '2026-12-31', '12-31'],
        ['2026-04-30', '2026-05-01', '5-1'],
    ])('shows items from %s and the adjacent date %s', (today, adjacent, label) => {
        document.body.innerHTML = '<div id="full-calendar"></div>';
        const [year, month, day] = today.split('-').map(Number);
        global.curr_year = year;
        global.curr_month = month;
        global.curr_day = day;
        const item = { class: 'btn-nav', url: '', icon: '', submission: '', status_note: '' };
        const note = { ...item, status: 'text', course: 'Superuser' };
        global.global_items_by_date = {
            [today]: [{ ...note, title: 'Office hours' }],
            [adjacent]: [{ ...note, title: 'Classes resume' }],
        };
        global.gradeables_by_date = {
            [adjacent]: [{ ...item, title: 'Homework', course: 'CSCI', status: 'open', show_due: true, submission_open: true }],
        };

        window.loadCalendar(month, year, day, view);

        expect(document.querySelectorAll('.cal-gradeable-item')).toHaveLength(3);
        expect(document.querySelector(`#cell-${today} .cal-gradeable-item`).textContent).toBe('Office hours');
        const cell = document.getElementById(`cell-${adjacent}`);
        expect(cell.querySelector('.cal-next-month-date').textContent).toBe(label);
        const items = cell.querySelectorAll('.cal-gradeable-item');
        expect(Array.from(items, (item) => item.textContent)).toEqual(expect.arrayContaining(['Classes resume', 'Homework']));
    });
});
