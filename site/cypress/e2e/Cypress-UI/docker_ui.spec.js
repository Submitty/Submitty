const docker_ui_path = '/admin/docker';

/**
 * This test is designed for a single run --
 * It will not work if the system is already updated.
 *
 * To revert the states:
 *  - pushd /usr/local/submitty/config
 *  - jq '{default: .default}' autograding_containers.json | sponge autograding_containers.json
 *  - chown submitty_php:submitty_daemonphp autograding_containers.json
 *  - popd
 *
 * If `sponge' command is missing, install `moreutils' package, or edit the file manually:
 * {
 *     "default": [
 *         "submitty/autograding-default:latest",
 *         "submitty/python:latest",
 *         "submitty/clang:latest",
 *         "submitty/gcc:latest",
 *         "submitty/rust:latest",
 *         "submitty/java:latest",
 *         "submitty/pdflatex:latest"
 *     ],
 *     "python": [
 *         "submitty/autograding-default:latest",
 *         "submitty/python:latest"
 *     ],
 *     "cpp": [
 *         "submitty/autograding-default:latest",
 *         "submitty/clang:latest",
 *         "submitty/gcc:latest"
 *     ],
 *     "notebook": [
 *         "submitty/autograding-default:latest"
 *     ]
 * }
 */

describe('Docker UI Test', () => {
    beforeEach(() => {
        cy.login();
        cy.visit(docker_ui_path);
    });

    it('Should update the machine information', () => {
        // Click "Update dockers and machines" button
        cy.get('[data-testid="update-machines"]')
            .first()
            .should('contain', ' Update dockers and machines')
            .click();
        // Should prompt a success message
        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'Changes applying...');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'Changes applying...');

        // Allow the system to update the info
        // Don't reload so the log stays visible
        cy.get('[data-testid="docker-status"]')
            .eq(0, { timeout: 60000 })
            .should('contain.text', 'Changes applied, manually reload the page to view them!');

        cy.get('[data-testid="docker-status"]')
            .eq(1, { timeout: 60000 }) // <-- Move timeout here
            .should('contain.text', 'Changes applied, manually reload the page to view them!');

        // Log button should now be visible on both copies
        cy.get('[data-testid="docker-log-button"]').eq(0).should('be.visible');
        cy.get('[data-testid="docker-log-button"]').eq(1).should('be.visible');

        // Click one Log button, the closes log should open
        cy.get('[data-testid="docker-log-button"]').eq(0).click();
        cy.get('[data-testid="docker-status-log"]').eq(0).should('be.visible');
        cy.get('[data-testid="docker-status-log"]').eq(1).should('not.be.visible');

        // Both logs should show identical log content (this works even if the log isn't visible)
        cy.get('[data-testid="docker-status-log"]').eq(0).invoke('text').then((topText) => {
            cy.get('[data-testid="docker-status-log"]').eq(1).invoke('text').should('eq', topText);
        });

        // Now reload
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-version"]')
                .invoke('text')
                .then((text) => {
                    return text !== 'Unknown';
                });
        }, 10000);

        // Updated time should not be "Unknown"
        cy.get('[data-testid="systemwide-info"]')
            .should('not.contain.text', 'Unknown');
        // Updated OS info should not be empty
        cy.get('[data-testid="system-info"]')
            .should('not.be.empty');
        // Updated docker version should not be "Unknown"
        cy.get('[data-testid="docker-version"]')
            .should('not.contain.text', 'Unknown');
    });

    it('Should filter images with tags', () => {
        // This tag has no images
        cy.get('button[data-capability=\'et-cetera\']')
            .click();
        cy.get('[data-testid="image-row"]')
            .should('not.be.visible');
        // Default filter should have all images
        cy.get('button[data-capability=\'default\']')
            .click();
        cy.get('[data-testid="image-row"]')
            .should('be.visible');
    });

    it('Should not add invalid image', () => {
        // Check invalid format
        cy.get('#add-field')
            .clear();
        cy.get('#add-field')
            .type('submitty/invalid-image');
        cy.get('#docker-warning')
            .should('be.visible');
        cy.get('#send-button')
            .should('be.disabled');

        // Check valid format but invalid image
        cy.get('#add-field')
            .clear();
        cy.get('#add-field')
            .type('submitty/invalid-image:0.0');
        cy.get('#send-button')
            .should('not.be.disabled')
            .click();

        cy.get('[data-testid="popup-message"]')
            .should('have.text', 'submitty/invalid-image not found on DockerHub');
    });

    it('Should link existed image to a new tag', () => {
        // Verify DockerUI status is "Up-to-Date"
        cy.get('[data-testid="docker-status"]')
            .should('contain.text', 'Up-to-Date');

        // Check empty tag list, should have `et-cetera'
        cy.get('#capabilities-list')
            .contains('et-cetera');

        cy.intercept('POST', '**/admin/add_image').as('addImage');

        // Check valid format and valid image
        cy.get('#capability-form')
            .select('et-cetera');
        cy.get('#add-field')
            .clear();
        cy.get('#add-field')
            .type('submitty/autograding-default:latest');
        cy.get('#send-button')
            .should('not.be.disabled')
            .click();

        // Wait for the add image request to complete
        cy.wait('@addImage');

        // Check success message for adding to config
        cy.get('.alert-success')
            .should('contain.text', 'submitty/autograding-default:latest has been added to the configuration!');

        // Badge should show the same confirmation on both copies
        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'submitty/autograding-default:latest has been added to the configuration! Click "Update dockers and machines" to apply the changes.');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'submitty/autograding-default:latest has been added to the configuration! Click "Update dockers and machines" to apply the changes.');

        // Verify DockerUI status has changed to "Changes Pending"
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-status"]')
                .invoke('text')
                .then((text) => {
                    return text.includes('Changes Pending');
                });
        }, 2000);

        // Update the machine to link existing image to a new tag
        cy.get('[data-testid="update-machines"]')
            .first()
            .click();
        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'Changes applying...');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'Changes applying...');

        // Wait until the system updates
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-status"]')
                .invoke('text')
                .then((text) => {
                    return text.includes('Up-to-Date');
                });
        }, 10000, 500);

        // Check the empty tag list
        cy.get('#capabilities-list')
            .should('not.contain.text', 'et-cetera');

        // Try to add it again, should fail
        cy.get('#capability-form')
            .select('et-cetera');
        cy.get('#add-field')
            .clear();
        cy.get('#add-field')
            .type('submitty/autograding-default:latest');
        cy.get('#send-button')
            .should('not.be.disabled')
            .click();

        // add_image queries Docker Hub before rejecting the duplicate, which can take longer than the default timeout
        cy.wait('@addImage');

        cy.get('.alert-error')
            .should('have.text', 'submitty/autograding-default:latest '
            + 'already exists in capability et-cetera');
    });

    // NOTE: Can be refactored later to speed up the Cypress test since
    //       we need to wait for the system to install the image
    //       Currently, using one of the smaller images submitty/prolog:8.
    it('Should add new image and remove it', () => {
        // Verify DockerUI status is "Up-to-Date"
        cy.get('[data-testid="docker-status"]')
            .should('contain.text', 'Up-to-Date');

        cy.intercept('POST', '**/admin/add_image').as('addImage');

        // Add a new image
        cy.get('#capability-form')
            .select('python');
        cy.get('#add-field')
            .clear();
        cy.get('#add-field')
            .type('submitty/prolog:8');
        cy.get('#send-button')
            .should('not.be.disabled')
            .click();

        // Wait for the add image request to complete
        cy.wait('@addImage');

        // Check success message for adding to config
        cy.get('.alert-success')
            .should('contain.text', 'submitty/prolog:8 has been added to the configuration!');

        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'submitty/prolog:8 has been added to the configuration! Click "Update dockers and machines" to apply the changes.');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'submitty/prolog:8 has been added to the configuration! Click "Update dockers and machines" to apply the changes.');

        // Verify DockerUI status has changed to "Changes Pending"
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-status"]')
                .invoke('text')
                .then((text) => {
                    return text.includes('Changes Pending');
                });
        }, 2000);

        // Update the machine to pull the image
        cy.get('[data-testid="update-machines"]')
            .first()
            .click();
        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'Changes applying...');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'Changes applying...');

        // Allow the system to install the image and update UI
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('body').then(($body) => {
                const exists = $body.find('[data-image-id="submitty/prolog:8"]').length > 0;
                return exists;
            });
        }, 60000, 500);

        // Wait for 2 seconds so that file modification times are different. See https://github.com/Submitty/Submitty/pull/12216 for details.
        // eslint-disable-next-line cypress/no-unnecessary-waiting
        cy.wait(2000);
        cy.reload();

        // Verify DockerUI status is "Up-to-Date"
        cy.get('[data-testid="docker-status"]')
            .should('contain.text', 'Up-to-Date');

        // Check if the image can be removed
        cy.get('[data-image-id="submitty/prolog:8"]')
            .should('contain.text', 'Remove');

        cy.intercept('POST', '**/admin/remove_image').as('removeImage');

        // Open the remove dialog
        cy.get('[data-testid="remove-image-form"]').should('not.be.visible');
        cy.get('[data-image-id="submitty/prolog:8"]')
            .should('be.visible')
            .click();
        cy.get('[data-testid="remove-image-form"]').should('be.visible');

        // Submitting with nothing selected shows an error and sends no request
        cy.get('[data-testid="remove-image-submit"]').click();
        cy.get('[data-testid="remove-image-error"]')
            .should('contain.text', 'Select at least one name to remove.');
        cy.get('[data-testid="remove-image-form"]').should('be.visible');

        // Select the name and submit
        cy.get('[data-testid="remove-image-checkbox"]').should('have.length', 1);
        cy.get('[data-testid="remove-image-checkbox"][value="submitty/prolog:8"]').check();
        cy.get('[data-testid="remove-image-checkbox"][value="submitty/prolog:8"]').should('be.checked');
        cy.get('[data-testid="remove-image-submit"]').click();
        cy.get('[data-testid="remove-image-form"]').should('not.be.visible');

        cy.wait('@removeImage');

        cy.get('.alert-success')
            .should('contain.text', 'submitty/prolog:8 has been removed from the configuration.');

        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'submitty/prolog:8 has been removed from the configuration! Click "Update dockers and machines" to apply the changes.');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'submitty/prolog:8 has been removed from the configuration! Click "Update dockers and machines" to apply the changes.');

        // Verify DockerUI status has changed to "Changes Pending"
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-status"]')
                .invoke('text')
                .then((text) => {
                    return text.includes('Changes Pending');
                });
        }, 2000);

        // Update the machine to remove the image
        cy.get('[data-testid="update-machines"]')
            .first()
            .click();
        cy.get('[data-testid="docker-status"]')
            .eq(0)
            .should('contain.text', 'Changes applying...');
        cy.get('[data-testid="docker-status"]')
            .eq(1)
            .should('contain.text', 'Changes applying...');

        // Reload the page and wait until the image is removed
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('body').then(($body) => {
                const exists = $body.find('[data-image-id="submitty/prolog:8"]').length > 0;
                return !exists;
            });
        }, 60000, 500);

        cy.reload();

        // Wait until the system updates
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="docker-status"]')
                .invoke('text')
                .then((text) => {
                    return text.includes('Up-to-Date');
                });
        }, 10000, 500);

        // Final verification
        cy.get('[data-image-id="submitty/prolog:8"]')
            .should('not.exist');
    });

    // This test also tests instructor permissions to remove an image they should not be able to remove in the removal modal
    it('Should not remove an image the user does not own', () => {
        cy.get('[data-testid="docker-status"]').should('contain.text', 'Up-to-Date');

        cy.intercept('POST', '**/admin/add_image').as('addImage');

        // Add a tag that shares an underlying image with the default submitty/python:latest
        cy.get('#capability-form').select('python');
        cy.get('#add-field').clear();
        cy.get('#add-field').type('submitty/python:3.10');
        cy.get('#send-button').should('not.be.disabled').click();
        cy.wait('@addImage');

        cy.get('[data-testid="update-machines"]')
            .first()
            .click();

        // Wait for the tag to be pulled and reported as an alias of the existing image
        // eslint-disable-next-line no-restricted-syntax
        cy.waitAndReloadUntil(() => {
            return cy.get('[data-testid="image-row"]').then(($rows) => {
                return $rows.filter(':contains("submitty/python:3.10")').length > 0;
            });
        }, 60000, 500);

        // The primary name is the one that appears first in the config, so the new tag is an alias
        cy.get('[data-image-id="submitty/python:3.10"]').should('not.exist');
        cy.get('[data-testid="image-row"][data-primary-name="submitty/python:latest"]')
            .find('.tag-list')
            .should('contain.text', 'submitty/python:3.10');

        cy.intercept('POST', '**/admin/remove_image').as('removeImage');

        // Both names should be offered, with the primary listed first
        cy.get('[data-image-id="submitty/python:latest"]').click();
        cy.get('[data-testid="remove-image-form"]').should('be.visible');
        cy.get('[data-testid="remove-image-intro-multiple"]').should('be.visible');
        cy.get('[data-testid="remove-image-checkbox"]').should('have.length', 2);
        cy.get('[data-testid="remove-image-checkbox"]').eq(0).should('have.value', 'submitty/python:latest');
        cy.get('[data-testid="remove-image-checkbox"]').eq(1).should('have.value', 'submitty/python:3.10');
        cy.get('[data-testid="remove-image-options"]').should('contain.text', 'submitty/python:latest (primary)');

        cy.get('[data-testid="remove-image-checkbox"][value="submitty/python:3.10"]').check();
        cy.get('[data-testid="remove-image-checkbox"][value="submitty/python:latest"]').should('be.disabled');
        cy.get('[data-testid="remove-image-submit"]').click();
        cy.wait('@removeImage');

        cy.get('.alert-success')
            .should('contain.text', 'submitty/python:3.10 has been removed from the configuration.');

        // The default survives
        cy.reload();
        cy.get('[data-testid="image-row"][data-primary-name="submitty/python:latest"]')
            .should('exist');
    });

    it('Should not show remove option on system images to non-superusers', () => {
        // The default image is listed
        cy.get('[data-testid="image-row"]')
            .contains('submitty/autograding-default');

        // Default images have no owner, so a faculty user cannot remove them
        cy.get('[data-image-id="submitty/autograding-default:latest"]')
            .should('not.exist');
    });

    it('Should reject direct removal of a system image by a non-superuser', () => {
        cy.window().then((win) => {
            cy.request({
                method: 'POST',
                url: '/admin/remove_image',
                form: true,
                body: {
                    'images[]': 'submitty/autograding-default:latest',
                    'csrf_token': win.csrfToken,
                },
            }).then((response) => {
                const json = typeof response.body === 'string' ? JSON.parse(response.body) : response.body;
                expect(json.status).to.eq('fail');
                expect(json.message).to.contain('managed by another instructor/superuser: submitty/autograding-default:latest');
            });
        });

        // The image is still listed
        cy.reload();
        cy.get('[data-testid="image-row"]')
            .contains('submitty/autograding-default');
    });

    it('Should allow a superuser to remove system images', () => {
        cy.logout();
        cy.login('superuser');
        cy.visit(docker_ui_path);

        // Superusers can remove default images
        cy.get('[data-testid="remove-image-form"]').should('not.be.visible');
        cy.get('[data-image-id="submitty/autograding-default:latest"]')
            .should('be.visible')
            .click();
        cy.get('[data-testid="remove-image-form"]').should('be.visible');

        // Every name on the image is removable by a superuser
        cy.get('[data-testid="remove-image-checkbox"]')
            .should('not.be.disabled');

        // Don't actually remove the default image
        cy.get('[data-testid="remove-image-cancel"]').click();
        cy.get('[data-testid="remove-image-form"]').should('not.be.visible');
    });

    it('Should test instructor user permissions', () => {
        // Logout current user
        cy.logout();

        // Login as an instructor but not a faculty member
        cy.login('manne');
        cy.visit(docker_ui_path);

        // Update docker and machines button should not exist
        cy.get('[data-testid="update-machines"]').should('not.exist');

        // images should be visible
        cy.get('[data-testid="image-row"]').should('exist');
        cy.get('[data-testid="image-row"]').contains('submitty/autograding-default');

        // Add image to capability section should not exist
        cy.get('[data-testid="add-image-to-capability"]').should('not.exist');

        // Should show permission error message
        cy.get('[data-testid="no-permission-banner"]').should('contain.text', 'You do not have permission to add images to capabilities.');
    });
});
