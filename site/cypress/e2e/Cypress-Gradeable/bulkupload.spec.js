describe('Test cases revolving around non bulk uploading', () => {
    ['ta', 'instructor'].forEach((user) => {
        it(`${user} should have grader submission options`, () => {
            cy.login(user);
            cy.visit(['sample', 'gradeable', 'grading_homework_pdf']);
            cy.get('[data-testid="radio-student-upload"]').click();
            cy.get('[data-testid="submit-student-userid"]').should('be.visible');
            cy.get('#submission-mode-warning > .warning').should('have.text', 'Warning: Submitting files for a student!');
        });
    });
});

describe('Test cases revolving around bulk uploading', () => {
    ['instructor'].forEach((user) => {
        it(`${user} should have options to bulk upload by QR code, pages, and assign them to students`, () => {
            cy.login(user);
            cy.visit(['sample', 'gradeable', 'bulk_upload_test']);

            // Remove PDFs left over from an earlier failed run so the file counts below start from zero
            cy.get('body').then(($body) => {
                if ($body.find('[data-testid="bulk-delete-all"]').length > 0) {
                    cy.get('[data-testid="radio-bulk-upload"]').click();
                    cy.get('[data-testid="bulk-delete-all"]').click();
                    cy.get('[data-testid="assign-box"]').contains('0 files ready to assign', { timeout: 30000 });
                    cy.reload();
                }
            });

            // Grader submission options
            cy.get('[data-testid="radio-student-upload"]').click();
            cy.get('[data-testid="submit-student-userid"]').should('be.visible');
            cy.get('#submission-mode-warning > .warning').should('have.text', 'Warning: Submitting files for a student!');

            cy.get('[data-testid="radio-bulk-upload"]').click();
            cy.get('[data-testid="split-by-qr-code"]').should('be.visible');
            cy.get('[data-testid="split-by-page-count"]').should('be.visible');
            cy.get('#submission-mode-warning > .warning').should('have.text', 'Warning: Submitting files for bulk upload!');

            // split by page count
            cy.get('[data-testid="split-by-page-count"]').type('1');

            // Bulk upload
            cy.get('[data-testid="select-files"]').selectFile('cypress/fixtures/bulk_upload.pdf', { force: true });
            cy.get('[data-testid="submit-gradeable"]').click();
            cy.get('[data-testid="assign-box"]').contains('2 files ready to assign', { timeout: 10000 });
            // reload to load the new files
            cy.reload();
            cy.get('[data-testid="bulk-delete-all"]').click();
            cy.get('[data-testid="assign-box"]').contains('0 files ready to assign', { timeout: 10000 });

            // Bulk upload with QR Code
            cy.get('[data-testid="split-by-qr-code"]').check();
            cy.get('[data-testid="select-files"]').selectFile('cypress/fixtures/bulk_upload_qr.pdf', { force: true });
            cy.get('[data-testid="submit-gradeable"]').click();
            cy.get('[data-testid="assign-box"]').contains('2 files ready to assign', { timeout: 10000 });
            cy.reload();
            cy.get('[data-testid="bulk-delete-all"]').click();
            cy.get('[data-testid="assign-box"]').contains('0 files ready to assign', { timeout: 10000 });

            // Bulk upload with QR code, detect and assign a test to studentID
            cy.get('[data-testid="select-files"]').selectFile('cypress/fixtures/bulk_upload_qr.pdf', { force: true });
            cy.get('[data-testid="submit-gradeable"]').click();
            cy.get('[data-testid="assign-box"]').contains('2 files ready to assign', { timeout: 10000 });
            cy.reload();
            cy.get('[data-testid="bulk-user-id-1"]').should('have.value', 'adamsg');
            // assign adamsg their test
            cy.intercept('**/gradeable/bulk_upload_test/verify*').as('verifyUser');
            cy.intercept('**/gradeable/bulk_upload_test/split_pdf/upload*').as('assignUpload');
            cy.get('[data-testid="bulk-submit-1"]').click();
            // If adamsg already has a submission (e.g. from an earlier run), a popup asks which files to keep
            cy.wait('@verifyUser').then(({ response }) => {
                const body = typeof response.body === 'string' ? JSON.parse(response.body) : response.body;
                if (body.data.previous_submission !== false) {
                    cy.get('[data-testid="previous-submission-new-files"]').check({ force: true });
                    cy.get('[data-testid="previous-submission-submit"]').click();
                }
            });
            cy.wait('@assignUpload');
            cy.get('[data-testid="bulk-delete-all"]').click();
            cy.get('[data-testid="assign-box"]').contains('0 files ready to assign', { timeout: 10000 });

            // confirm that adamsg has a test
            cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'grading', 'details']);
            cy.get('[data-testid="view-sections"]').click();
            cy.get('[data-testid="grade-table"]').contains('adamsg').parent().get('[data-testid="grade-button"]').contains('Grade');
        });
    });

    it('instructor should be able to sort the bulk upload forensics table', () => {
        cy.login('instructor');
        cy.visit(['sample', 'gradeable', 'bulk_upload_test']);

        // Assign one page of the same bulk upload to each of two students
        cy.get('[data-testid="radio-bulk-upload"]').click();
        cy.get('[data-testid="split-by-page-count"]').type('1');
        cy.get('[data-testid="select-files"]').selectFile('cypress/fixtures/bulk_upload.pdf', { force: true });
        cy.get('[data-testid="submit-gradeable"]').click();
        cy.get('[data-testid="assign-box"]').contains('2 files ready to assign', { timeout: 10000 });
        cy.reload();
        ['adamsg', 'aphacker'].forEach((student) => {
            cy.intercept('**/gradeable/bulk_upload_test/verify*').as('verifyUser');
            cy.intercept('**/gradeable/bulk_upload_test/split_pdf/upload*').as('assignUpload');
            cy.get('[data-testid="bulk-user-id-1"]').clear();
            cy.get('[data-testid="bulk-user-id-1"]').type(student);
            cy.get('[data-testid="bulk-submit-1"]').click();
            cy.wait('@verifyUser').then(({ response }) => {
                const body = typeof response.body === 'string' ? JSON.parse(response.body) : response.body;
                if (body.data.previous_submission !== false) {
                    cy.get('[data-testid="previous-submission-new-files"]').check({ force: true });
                    cy.get('[data-testid="previous-submission-submit"]').click();
                }
            });
            cy.wait('@assignUpload').its('response.statusCode').should('eq', 200);
            cy.reload();
        });

        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'bulk_stats']);
        const shouldBeSorted = (column, direction) => {
            cy.get(`[data-testid="forensics-row"] td:nth-child(${column})`).should(($cells) => {
                const values = [...$cells].map((cell) => cell.textContent.trim());
                expect(values).to.have.length.of.at.least(2);
                const sorted = [...values].sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
                expect(values).to.deep.equal(direction === 'ASC' ? sorted : sorted.reverse());
            });
        };

        cy.get('[data-sort-key="user"]').click();
        shouldBeSorted(1, 'ASC');
        cy.get('[data-sort-key="user"]').click();
        shouldBeSorted(1, 'DESC');
        // The sort order should persist after a reload
        cy.reload();
        shouldBeSorted(1, 'DESC');

        cy.get('[data-sort-key="filepath"]').click();
        shouldBeSorted(4, 'ASC');
        cy.get('[data-sort-key="filepath"]').click();
        shouldBeSorted(4, 'DESC');

        // On small screens the rows are shown as cards, sorting should still be available
        cy.viewport('iphone-x');
        cy.get('[data-sort-key="user"]').should('be.visible').click();
        shouldBeSorted(1, 'ASC');
        cy.get('[data-testid="forensics-row"]').first().should('have.css', 'display', 'block');

        // Timestamps need to start with the year to be sortable
        cy.get('[data-testid="forensics-row"]').each(($row) => {
            cy.wrap($row).find('td').eq(1).invoke('text').should('match', /^\s*\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/);
            cy.wrap($row).find('td').eq(2).invoke('text').should('match', /^\s*\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/);
        });
    });
});
describe('Mentor visibility of upload.pdf for bulk uploaded exams', () => {
    it('upload.pdf visibility should follow blind grading and page assignment rules', () => {
        // Note: At some point, once there are more bulk upload type gradeables available for testing
        // that have submissions and grading already open, the following checks should be made on those gradeables instead.

        // Instructor uploads exam
        cy.login('instructor');
        cy.visit(['sample', 'gradeable', 'bulk_upload_test']);

        cy.get('[data-testid="radio-student-upload"]').click();
        cy.get('[data-testid="submit-student-userid"]').type('adamsg');
        cy.get('#submission-mode-warning > .warning').should('contain', 'Submitting files for a student');

        cy.get('[data-testid="select-files"]').selectFile('cypress/fixtures/bulk_upload.pdf', { force: true });
        cy.get('[data-testid="submit-gradeable"]').click();

        cy.get('[data-testid="assign-box"]', { timeout: 10000 }).should('exist');

        // Enable blind grading for mentors
        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'update']);

        cy.contains('Grader Assignment').click();

        cy.get('#all_access').click();
        cy.get('#all_access').should('be.checked');
        cy.get('#unblind_limited_access_grading').click();
        cy.get('#unblind_limited_access_grading').should('be.checked');

        cy.get('#blind_limited_access_grading').click();
        cy.get('#blind_limited_access_grading').should('be.checked');
        cy.get('[data-testid="save-status"]', { timeout: 10000 }).should('contain.text', 'All Changes Saved');

        // Open gradeable for TA / Mentor Grading
        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'update']);
        cy.contains('Dates').click();
        cy.get('[data-testid="grade_start_date"]').clear();
        cy.get('[data-testid="grade_start_date"]').type('1976-01-01 00:00:00');
        cy.get('[data-testid="grade_start_date"]').type('{enter}');

        cy.logout();

        // Mentor checks submissions
        cy.login('grader');

        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'grading', 'details'], { timeout: 10000 });

        cy.get('[data-testid="popup-save-button"]').scrollIntoView();
        cy.get('[data-testid="popup-save-button"]').click();

        cy.get('[data-testid="grade-table"]', { timeout: 10000 }).should('be.visible');
        cy.get('[data-testid="grade-table"]')
            .find('[data-testid="grade-button"]')
            .contains('Grade')
            .first()
            .click();

        cy.get('[data-testid="show-submission"]').click();
        cy.get('#submissions').click();

        cy.contains('upload.pdf').should('not.exist');

        cy.logout();

        // Enable page assignments
        cy.login('instructor');

        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'update']);
        cy.get('body').should('not.contain', 'Login');
        cy.contains('Rubric').click();

        cy.get('#yes_pdf_page').click();
        cy.get('#yes_pdf_page').should('be.checked');

        cy.logout();

        // Mentor checks again
        cy.login('grader');

        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'grading', 'details']);
        cy.get('body').should('not.contain', 'Login');

        cy.get('[data-testid="grade-table"]', { timeout: 10000 }).should('be.visible');
        cy.get('[data-testid="grade-table"]')
            .find('[data-testid="grade-button"]')
            .contains('Grade')
            .first()
            .click();

        cy.get('#submissions').click();
        cy.contains('upload.pdf').should('not.exist');
        cy.logout();

        // Disable both conditions
        cy.login('instructor');

        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'update']);

        cy.contains('Grader Assignment').click();

        cy.get('#blind_limited_access_grading').click();
        cy.get('#blind_limited_access_grading').should('be.checked');
        cy.get('#unblind_limited_access_grading').click();
        cy.get('#unblind_limited_access_grading').should('be.checked');
        cy.get('[data-testid="save-status"]', { timeout: 10000 }).should('contain.text', 'All Changes Saved');

        cy.contains('Rubric').click();
        cy.get('#no_pdf_page').click();
        cy.get('#no_pdf_page').should('be.checked');
        cy.logout();

        // Mentor now sees upload.pdf
        cy.login('grader');
        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'grading', 'details']);
        cy.get('body').should('not.contain', 'Login');

        cy.get('[data-testid="grade-table"]', { timeout: 10000 }).should('be.visible');

        cy.get('[data-testid="grade-table"]')
            .find('[data-testid="grade-button"]')
            .contains('Grade')
            .first()
            .click();

        cy.get('#submissions').click();
        cy.contains('upload.pdf').should('exist');

        // return the gradeable to the original date configuration
        cy.logout();
        cy.login('instructor');
        cy.visit(['sample', 'gradeable', 'bulk_upload_test', 'update']);
        cy.contains('Dates').click();
        cy.get('[data-testid="grade_start_date"]').clear();
        cy.get('[data-testid="grade_start_date"]').type('9997-12-31 23:59:59');
        cy.get('[data-testid="grade_start_date"]').type('{enter}');
    });
});

describe('Test cases revolving around creating a bulk upload gradeable', () => {
    it('should default to no due date but a grades released date', () => {
        cy.login('instructor');
        cy.visit(['sample', 'gradeable']);
        cy.get('[data-testid=create-gradeable-title]').type('BulkUploadDefaults');
        cy.get('[data-testid=create-gradeable-id]').type('BulkUploadDefaults');
        // force needed to click radio button
        cy.get('#radio_ef_bulk_upload').check({ force: true });
        cy.get('[data-testid=create-gradeable-btn]').click();

        cy.visit(['sample', 'gradeable', 'BulkUploadDefaults', 'update?nav_tab=5']);
        cy.get('#has_due_date_no').should('be.checked');
        cy.get('#date_due').should('not.be.visible');
        cy.get('#has_release_date_yes').should('be.checked');
        cy.get('#date_released').should('be.visible');

        cy.visit(['sample']);
        cy.get('[data-testid="BulkUploadDefaults"] [title="Delete Gradeable"]').click();
        cy.get('[data-testid="confirm-delete-gradeable"]').click();
        cy.get('[data-testid="BulkUploadDefaults"] [title="Delete Gradeable"]').should('not.exist');
    });
});
