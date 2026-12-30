import { verifyWebSocketStatus } from '../../support/utils';

const gradeableId = 'grades_released_homework';
const gradeInquiryDeadlineDate = '9998-01-01 00:00:00';
const beforeGradeInquiryStartDate = '1970-01-01 00:00:00';
const originalGradeInquiryDate = '1974-01-08 23:59:59';

describe('Test cases revolving around grade inquiries', () => {
    const setGradeInquiriesForGradeable = (gradeableId, date = null) => {
        cy.visit(['sample', 'gradeable', gradeableId, 'update']);
        cy.get('[data-testid="yes-grade-inquiry-allowed"]').click();
        cy.get('[data-testid="yes-component"]').click();
        cy.contains('Dates').click();
        cy.get('[data-testid="grade-inquiry-due-date"]').click();
        cy.get('[data-testid="grade-inquiry-due-date"]').should('be.visible');
        cy.get('[data-testid="grade-inquiry-due-date"]').clear();
        cy.get('[data-testid="grade-inquiry-due-date"]').type(date);
        cy.get('[data-testid="grade-inquiry-due-date"]').type('{enter}');
        cy.get('[data-testid="save-status"]', { timeout: 10000 }).should('have.text', 'All Changes Saved');
    };

    it('should test normal submission grade inquiry panel', () => {
        // grade inquiry ended
        cy.login();
        cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
        cy.get('[data-testid="view-sections"]').click();
        cy.get('[data-testid="grade-button"]').eq(4).click();
        cy.get('[data-testid="grade-inquiry-info-btn"]').click();
        cy.get('[data-testid="grading-label"]').should('contain', 'Grade Inquiry');
        cy.get('[data-testid="grade-inquiry-actions"]').should('not.exist');

        // grade inquiry in progress
        setGradeInquiriesForGradeable(gradeableId, gradeInquiryDeadlineDate);
        cy.get('[data-testid="grade-inquiry-dates-warning"]').should('not.be.visible');
        cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
        cy.get('[data-testid="grade-button"]').eq(3).click();
        cy.get('[data-testid="grading-label"]').should('contain', 'Grade Inquiry');
        cy.get('[data-testid="grade-inquiry-actions"]').contains('Submit Grade Inquiry').should('be.disabled');
        cy.get('[data-testid="component-tab-36"]').click();
        cy.get('[data-testid="reply-text-area-36"]').click();
        cy.get('[data-testid="reply-text-area-36"]').type('Submitty');
        cy.get('[data-testid="markdown-mode-tab-preview"]').first().should('exist');
        cy.get('[data-testid="grade-inquiry-actions"]').contains('Submit Grade Inquiry').should('not.be.disabled');
        cy.reload();
        cy.get('[data-testid^="reply-text-area-"]').first().should('have.value', 'Submitty');
        cy.url().should('not.match', /\/gradeable\/\d+\/grading\/details$/).then(() => {
            verifyWebSocketStatus();
        });
    });

    it('Should test if users can see grade inquiry panel/containers', () => {
        ['ta', 'grader'].forEach((user) => {
            cy.login(user);
            cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
            cy.get('[data-testid="popup-window"]').should('exist');
            cy.get('[data-testid="close-button"]').should('exist');
            cy.get('[data-testid="popup-save-button"]').should('exist');
            cy.get('[data-testid="popup-save-button"]').click();
            if (user === 'ta') {
                cy.get('[data-testid="view-sections"]').click();
                cy.get('[data-testid="inquiry-only-label"]').should('exist');
                cy.get('[data-testid="grade-button"]').eq(4).click();
                cy.get('[data-testid="grade-inquiry-info-btn"]').click();
                cy.get('[data-testid="grading-label"]').should('contain', 'Grade Inquiry');
                cy.get('[data-testid="grade-inquiry-actions"]').contains('Submit Grade Inquiry').should('be.disabled');
                cy.get('[data-testid="reply-text-area-36"]').click();
                cy.get('[data-testid="reply-text-area-36"]').type('Submitty');
                cy.get('[data-testid="markdown-mode-tab-preview"]').first().should('exist');
                cy.get('[data-testid="grade-inquiry-actions"]').contains('Submit Grade Inquiry').should('not.be.disabled');
                cy.url().should('not.match', /\/gradeable\/\d+\/grading\/details$/).then(() => {
                    verifyWebSocketStatus();
                });
            }
            else {
                cy.get('[data-testid="inquiry-only-label"]').should('not.exist');
                cy.get('[data-testid="grade-button"]').eq(4).click();
                cy.get('[data-testid="grade-inquiry-info-btn"]').should('not.exist');
                cy.get('[data-testid="grade-inquiry-inner-info"]').should('not.exist');
            }

            // redirect page in order to avoid race condition
            cy.visit('/');

            // need to clear local storage to refresh grader's responsibility page
            cy.logout();
            cy.clearCookies();
            cy.clearLocalStorage();
        });

        // student view
        cy.login('bitdiddle');
        cy.visit(['sample', 'gradeable', gradeableId]);
        cy.get('[data-testid="grade-inquiry-container"]').should('contain.text', 'Grade inquiries are due by 9998-01-01 @ 12:00 AM EST').then(() => {
            verifyWebSocketStatus();
        });
    });
    it('should test cases regarding abnormal grade inquiry dates', () => {
        cy.login();
        setGradeInquiriesForGradeable(gradeableId, beforeGradeInquiryStartDate);
        cy.get('[data-testid="grade-inquiry-dates-warning"]').should('be.visible');
        cy.get('[data-testid="grade-inquiry-dates-warning"]').should('have.text', 'Warning: Grade Inquiry ends before it starts. Students will not be able to make Grade Inquires.');

        // TA / Instructor view
        cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
        cy.get('[data-testid="view-sections"]').click();
        cy.get('[data-testid="grade-button"]').eq(3).click();
        cy.get('[data-testid="grade-inquiry-info-btn"]').click();
        cy.get('[data-testid="invalid-grade-inquiry"]').should('exist');
        cy.get('[data-testid="invalid-grade-inquiry"]').should('have.text', 'Grade inquiries will not start. Contact the instructor if this is unexpected.');
        cy.get('[data-testid="component-tab-36"]').should('not.exist');

        // student view
        cy.login('bitdiddle');
        cy.visit(['sample', 'gradeable', gradeableId]);
        cy.get('[data-testid="grade-inquiry-container"]').should('contain', 'There will be no grade inquiries. Contact the instructor if this is a mistake.');
    });

    describe('Open grade inquiries', () => {
        const peerGradeableId = 'grading_pdf_peer_homework';
        const inquiries = [
            { gradeable: gradeableId, student: 'boehmd', originalDueDate: originalGradeInquiryDate },
            { gradeable: peerGradeableId, student: 'champd', originalDueDate: '1974-01-13 23:59:59' },
        ];

        const sendRequest = (urlParts, body) => {
            return cy.window().then((win) => cy.request({
                method: 'POST',
                url: win.buildCourseUrl(['gradeable', ...urlParts]),
                form: true,
                body: { ...body, csrf_token: win.csrfToken },
            })).its('body');
        };

        const sendInquiryRequest = (gradeable, student, action) => {
            return sendRequest([gradeable, 'grade_inquiry', action], {
                submitter_id: student,
                gc_id: 0,
                replyTextArea: 'Please check my grade again',
            });
        };

        const setDueDate = (gradeable, date) => {
            sendRequest([gradeable, 'update'], { grade_inquiry_due_date: date }).should('contain', 'success');
        };

        const setInquiryOpen = (gradeable, student, open) => {
            sendInquiryRequest(gradeable, student, 'discussion').then((body) => {
                if (body.includes('Unresolved Grade Inquiry') !== open) {
                    sendInquiryRequest(gradeable, student, 'toggle_status').should('contain', 'success');
                }
            });
        };

        before(() => {
            cy.login();
            cy.visit(['sample']);
            inquiries.forEach(({ gradeable, student }) => {
                setDueDate(gradeable, gradeInquiryDeadlineDate);
                sendInquiryRequest(gradeable, student, 'new');
                setInquiryOpen(gradeable, student, true);
            });
        });

        after(() => {
            cy.login();
            cy.visit(['sample']);
            inquiries.forEach(({ gradeable, student, originalDueDate }) => {
                setInquiryOpen(gradeable, student, false);
                setDueDate(gradeable, originalDueDate);
            });
        });

        afterEach(() => {
            cy.visit('/');
            cy.logout();
        });

        it('should show open grade inquiries to full access graders', () => {
            cy.login('ta');
            cy.visit(['sample']);
            cy.get(`[data-testid="${gradeableId}"]`).should('contain', 'REGRADE');
            cy.get(`[data-testid="${gradeableId}"]`).find('[data-testid="grade-btn"]').should('not.exist');
            cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'status']);
            cy.contains('li', 'Grade Inquiries').should('exist');
            cy.get('#container-rubric').should('contain', 'Grade Inquiries:');
            cy.setCookie('grading_view_sections', 'all');
            cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
            cy.contains('[data-testid="grade-button"]', 'Grade Inquiry').should('exist');
        });

        it('should hide open grade inquiries from limited access graders', () => {
            cy.login('grader');
            cy.visit(['sample']);
            cy.get(`[data-testid="${gradeableId}"]`).find('[data-testid="grade-btn"]').should('exist');
            cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'status']);
            cy.get('#container-rubric').should('contain', 'Version Conflicts:');
            cy.contains('Grade Inquiries').should('not.exist');
            cy.visit(['sample', 'gradeable', gradeableId, 'grading', 'details']);
            cy.get('[data-testid="grade-button"]').should('exist').and('not.contain', 'Grade Inquiry');
        });

        it('should hide open grade inquiries from peer graders', () => {
            cy.login('aphacker');
            cy.visit(['sample']);
            cy.get(`[data-testid="${peerGradeableId}"]`).find('[data-testid="grade-btn"]').should('exist');
            cy.visit(['sample', 'gradeable', peerGradeableId, 'grading', 'details']);
            cy.get('[data-testid="grade-button"]').should('exist').and('not.contain', 'Grade Inquiry');
        });
    });

    after(() => {
        cy.login();
        setGradeInquiriesForGradeable(gradeableId, originalGradeInquiryDate);
    });
});
