#!/bin/bash


########################################################################################################################
########################################################################################################################
# this script must be run by root or sudo
if [[ "$UID" -ne "0" ]] ; then
    echo "ERROR: This script must be run by root or sudo"
    exit 1
fi

########################################################################################################################
########################################################################################################################

CONF_DIR="/var/local/submitty/config"
SUBMITTY_INSTALL_DIR=$(jq -r '.submitty_install_dir' "${CONF_DIR}/submitty.json")
CONF_DIR="$SUBMITTY_INSTALL_DIR/config"

SUBMITTY_REPOSITORY_DIR=$(jq -r '.submitty_repository' "${CONF_DIR}/submitty.json")
SUBMITTY_DATA_DIR=$(jq -r '.submitty_data_dir' "${CONF_DIR}/submitty.json")
SUBMISSION_URL=$(jq -r '.submission_url' "${CONF_DIR}/submitty.json")

PHP_USER=$(jq -r '.php_user' "${CONF_DIR}/submitty_users.json")
DAEMON_USER=$(jq -r '.daemon_user' "${CONF_DIR}/submitty_users.json")
CGI_USER=$(jq -r '.cgi_user' "${CONF_DIR}/submitty_users.json")

COURSE_BUILDERS_GROUP=$(jq -r '.course_builders_group' "${CONF_DIR}/submitty_users.json")

DATABASE_HOST=$(jq -r '.database_host' "${CONF_DIR}/database.json")
DATABASE_PORT=$(jq -r '.database_port' "${CONF_DIR}/database.json")
DATABASE_USER=$(jq -r '.database_user' "${CONF_DIR}/database.json")
DATABASE_PASS=$(jq -r '.database_password' "${CONF_DIR}/database.json")
DATABASE_COURSE_USER=$(jq -r '.database_course_user' "${CONF_DIR}/database.json")
echo $DATABASE_COURSE_USER
echo "--- $CONF_DIR"
########################################################################################################################
########################################################################################################################

CONN_STRING="-h ${DATABASE_HOST} -U ${DATABASE_USER} -p ${DATABASE_PORT}"

# Check that Submitty Master DB exists.
PGPASSWORD="${DATABASE_PASS}" psql ${CONN_STRING} -lqt | cut -d \| -f 1 | grep -qw submitty
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Submitty master database doesn't exist."
    exit 1
fi

#Ensure that tables exist within Submitty Master DB.
sql="SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename IN ('terms','courses','courses_users','sessions','users');"
table_count=`PGPASSWORD="${DATABASE_PASS}" psql ${CONN_STRING} -d submitty -tAc "${sql}"`
if [[ "$table_count" -ne "5" ]] ; then
    echo "ERROR: Submitty Master DB is invalid."
    exit 1
fi
archived=0
self_registration_type=0
while :; do
    case $1 in
        --archive)
            archived=1
            echo "archive"
            ;;
        --all-self-registration)
            self_registration_type=2
            echo "all self registration"
            ;;
        --request-self-registration)
            self_registration_type=1
            echo "request self registration"
            ;;
        *) # No more options, so break out of the loop.
            break
    esac

    shift
done
# Check that there are exactly 4 command line arguments.
if [[ "$#" -ne "4" ]] ; then
    echo "ERROR: Usage, wrong number of arguments"
    echo "   create_course.sh  [--all-self-registration|--request-self-registration|--archive] <semester>  <course>  <instructor username>  <ta group>"
    exit 1
fi

semester="$1"
course="$2"
instructor="$3"
ta_www_group="$4"

echo -e "\nCREATE COURSE:"
echo -e "  semester:     $semester"
echo -e "  course:       $course"
echo -e "  instructor:   $instructor"
echo -e "  ta_www_group: $ta_www_group"
echo -e "  status:       $archived"
echo -e "  self_registration_type: $self_registration_type\n"


########################################################################################################################
########################################################################################################################
# ERROR CHECKING ON THE ARGUMENTS

# the term and course are part of the course's paths and database name, so they
# may only contain lowercase letters, digits, and the underscore character
if [[ ! "$semester" =~ ^[[:lower:][:digit:]_]+$ ]] || [[ ! "$course" =~ ^[[:lower:][:digit:]_]+$ ]] ; then
    echo -e "ERROR: the term and course may only contain lowercase letters, digits, and underscores\n"
    exit 1
fi

# confirm that the instructor user exists
if ! id -u "$instructor" >/dev/null 2>&1 ; then
    echo -e "ERROR: $instructor user does not exist\n"
    exit 1
fi

# confirm that the ta_www_group exists
if ! getent group "$ta_www_group" >/dev/null 2>&1 ; then
    echo -e "ERROR: $ta_www_group group does not exist\n"
    exit 1
fi


# confirm that the instructor is a member of the $COURSE_BUILDERS_GROUP
if ! groups "$instructor" | grep -q "\b${COURSE_BUILDERS_GROUP}\b" ; then
    echo -e "ERROR: $instructor is not in group $COURSE_BUILDERS_GROUP\n"
    exit 1
fi

# confirm that the instructor, submitty_daemon, submitty_php, and submitty_cgi are members of the
# ta_www_group
if ! groups "$instructor" | grep -q "\b${ta_www_group}\b" ; then
    echo -e "ERROR: $instructor is not in group $ta_www_group\n"
    exit 1
fi
if ! groups "$PHP_USER" | grep -q "\b${ta_www_group}\b" ; then
    echo -e "ERROR: $PHP_USER is not in group $ta_www_group\n"
    exit 1
fi
if ! groups "$DAEMON_USER" | grep -q "\b${ta_www_group}\b" ; then
    echo -e "ERROR: $DAEMON_USER is not in group $ta_www_group\n"
    exit 1
fi
if ! groups "$CGI_USER" | grep -q "\b${ta_www_group}\b" ; then
    echo -e "ERROR: $CGI_USER is not in group $ta_www_group\n"
    exit 1
fi

# NOTE: the ta_www_group should also contain the usernames of any
#       additional instructors and/or head TAs who need read/write
#       access to these files

TERM_EXISTS=$(PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d submitty -AXtc "SELECT COUNT(*) FROM terms WHERE term_id='${semester}'")

if [[ "$TERM_EXISTS" -eq "0" ]] ; then
    echo "ERROR: Provided term ${semester} doesn't exist."
    exit 1
fi

########################################################################################################################
########################################################################################################################

course_dir="$SUBMITTY_DATA_DIR/courses/$semester/$course"

if [ -d "$course_dir" ]; then
    echo -e "ERROR: specific course directory $course_dir already exists"
    exit 1
fi


########################################################################################################################
########################################################################################################################

DATABASE_NAME="submitty_${semester}_${course}"

########################################################################################################################
########################################################################################################################

#this function takes a single argument, the name of the file to be edited
function replace_fillin_variables {
    sed -i -e "s|__CREATE_COURSE__FILLIN__SUBMITTY_INSTALL_DIR__|$SUBMITTY_INSTALL_DIR|g" "$1"
    sed -i -e "s|__CREATE_COURSE__FILLIN__SUBMITTY_DATA_DIR__|$SUBMITTY_DATA_DIR|g" "$1"
    sed -i -e "s|__CREATE_COURSE__FILLIN__SUBMISSION_URL__|$SUBMISSION_URL|g" "$1"

    sed -i -e "s|__CREATE_COURSE__FILLIN__SEMESTER__|$semester|g" "$1"
    sed -i -e "s|__CREATE_COURSE__FILLIN__COURSE__|$course|g" "$1"

    sed -i -e "s|__CREATE_COURSE__FILLIN__DATABASE_NAME__|$DATABASE_NAME|g" "$1"

    # FIXME: Add some error checking to make sure these values were filled in correctly
}


########################################################################################################################
########################################################################################################################

if [ ! -d "$SUBMITTY_DATA_DIR" ]; then
    echo -e "ERROR: base directory  $SUBMITTY_DATA_DIR  does not exist\n"
    exit 1
fi

if [ ! -d "$SUBMITTY_DATA_DIR/courses" ]; then
    echo -e "ERROR: courses directory  $SUBMITTY_DATA_DIR/courses  does not exist\n"
    exit 1
fi

if [ ! -d "$SUBMITTY_DATA_DIR/courses/$semester" ]; then
    mkdir                                 "$SUBMITTY_DATA_DIR/courses/$semester"
    chown "root:$COURSE_BUILDERS_GROUP"   "$SUBMITTY_DATA_DIR/courses/$semester"
    chmod 751                             "$SUBMITTY_DATA_DIR/courses/$semester"
fi

########################################################################################################################
########################################################################################################################

function create_and_set {
    permissions="$1"
    owner="$2"
    group="$3"
    directory="$4"
    mkdir                   "$directory"
    chown "$owner:$group"   "$directory"
    chmod "$permissions"    "$directory"
}


# top level course directory
# NOTE: Only root can open this directory while the script works inside it.  Otherwise, the instructor
#       or the group could swap an item for a link, and root would follow it.  They get access below,
#       once everything is in place.
#               drwx------          root           root              ./
create_and_set  u=rwx,g=,o=       "root"         "root"            "$course_dir"


#               drwxrws---         instructor     ta_www_group     build/
#               drwxrws---         instructor     ta_www_group     config/
create_and_set  u=rwx,g=rwxs,o=  "$instructor"  "$ta_www_group"  "$course_dir/build"
create_and_set  u=rwx,g=rwxs,o=  "$instructor"  "$ta_www_group"  "$course_dir/config"
create_and_set  u=rwx,g=rwxs,o=  "$instructor"  "$ta_www_group"  "$course_dir/config/build"
create_and_set  u=rwx,g=rwxs,o=  "$instructor"  "$ta_www_group"  "$course_dir/config/form"


# NOTE: when homework is installed, grading executables, code, & datafiles are placed here
#               drwxr-s---          instructor     ta_www_group     bin/
#               drwxr-s---          instructor     ta_www_group     provided_code/
#               drwxr-s---          instructor     ta_www_group     test_input/
#               drwxr-s---          instructor     ta_www_group     test_output/
#               drwxr-s---          instructor     ta_www_group     custom_validation_code/
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/bin"
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/provided_code"
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/instructor_solution"
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/test_input"
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/test_output"
create_and_set  u=rwx,g=rwxs,o=   "$instructor"  "$ta_www_group"  "$course_dir/custom_validation_code"


# NOTE: on each student submission, files are written to these directories
#               drwxr-s---        $PHP_USER           ta_www_group      submissions/
#               drwxrws---        $DAEMON_USER        ta_www_group      submissions_processed/
#               drwxr-s---        $PHP_USER           ta_www_group      config_upload/
#               drwxr-s---        $PHP_USER           ta_www_group      site/
#               drwxr-s---        $DAEMON_USER        ta_www_group      results/
#               drwxr-s---        $DAEMON_USER        ta_www_group      results_public/
#               drwxr-s---        $DAEMON_USER        ta_www_group      checkout/
#               drwxr-s---        $DAEMON_USER        ta_www_group      uploads/
#               drwxr-s---        $PHP_USER           ta_www_group      uploads/bulk_pdf/
#               drwxr-s---        $PHP_USER           ta_www_group      uploads/polls/
#               drwxrws---        $DAEMON_USER        ta_www_group      uploads/split_pdf/
#               drwxr-s---        $PHP_USER           ta_www_group      uploads/student_images/
#               drwxr-s---        $PHP_USER           ta_www_group      uploads/student_images/tmp
#               drwxrws---        $PHP_USER           ta_www_group      uploads/seating
#               drwxrws---        $PHP_USER           ta_www_group      rainbow_grades
#               drwxrws---        $DAEMON_USER        ta_www_group      lichen/
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/submissions"
create_and_set  u=rwx,g=rwxs,o=  "$DAEMON_USER"     "$ta_www_group"   "$course_dir/submissions_processed"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/forum_attachments"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/annotations"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/config_upload"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/site"
create_and_set  u=rwx,g=rxs,o=   "$DAEMON_USER"     "$ta_www_group"   "$course_dir/results"
create_and_set  u=rwx,g=rxs,o=   "$DAEMON_USER"     "$ta_www_group"   "$course_dir/generated_output"
create_and_set  u=rwx,g=rxs,o=   "$DAEMON_USER"     "$ta_www_group"   "$course_dir/results_public"
create_and_set  u=rwx,g=rxs,o=   "$DAEMON_USER"     "$ta_www_group"   "$course_dir/checkout"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/bulk_pdf"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/polls"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/student_images"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/student_images/tmp"
create_and_set  u=rwx,g=rxs,o=   "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/course_materials"
create_and_set  u=rwx,g=rwxs,o=  "$DAEMON_USER"     "$ta_www_group"   "$course_dir/uploads/split_pdf"
create_and_set  u=rwx,g=rwxs,o=  "$PHP_USER"        "$ta_www_group"   "$course_dir/uploads/seating"
create_and_set  u=rwx,g=rwxs,o=  "$PHP_USER"        "$ta_www_group"   "$course_dir/rainbow_grades"
create_and_set  u=rwx,g=rwxs,o=  "$DAEMON_USER"     "$ta_www_group"   "$course_dir/lichen"

# NOTE:    instructor uploads TA HW grade reports & overall grade scores here
#               drwxrws---         instructor      ta_www_group      reports
#               drwxrws---         instructor      ta_www_group      reports/summary_html
#               drwxrws---         $PHP_USER       ta_www_group      reports/all_grades
#               drwxrws---         $PHP_USER       ta_www_group      reports/seating
create_and_set  u=rwx,g=rwxs,o=  "$instructor"   "$ta_www_group"   "$course_dir/reports"
create_and_set  u=rwx,g=rwxs,o=  "$instructor"   "$ta_www_group"   "$course_dir/reports/summary_html"
create_and_set  u=rwx,g=rwxs,o=  "$PHP_USER"     "$ta_www_group"   "$course_dir/reports/all_grades"
create_and_set  u=rwx,g=rwxs,o=  "$PHP_USER"     "$ta_www_group"   "$course_dir/reports/seating"
create_and_set  u=rwx,g=rwxs,o=  "$PHP_USER"     "$ta_www_group"   "$course_dir/reports/polls"


########################################################################################################################
########################################################################################################################

# copy the build_course.sh script
cp "$SUBMITTY_INSTALL_DIR/sbin/build_course.sh" "$course_dir/BUILD_${course}.sh"
chown "$instructor:$ta_www_group" "$course_dir/BUILD_${course}.sh"
chmod 770 "$course_dir/BUILD_${course}.sh"
replace_fillin_variables "$course_dir/BUILD_${course}.sh"


# copy the config file for TA grading & replace the variables
cp "${SUBMITTY_REPOSITORY_DIR}/site/config/course_template.json" "${course_dir}/config/config.json"
chown "${PHP_USER}:${ta_www_group}" "${course_dir}/config/config.json"
chmod 660 "${course_dir}/config/config.json"
replace_fillin_variables "${course_dir}/config/config.json"


echo -e "Creating database ${DATABASE_NAME}\n"
PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d postgres -c "CREATE DATABASE ${DATABASE_NAME}"
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Failed to create database ${DATABASE_NAME}"
    exit 1
fi

PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d ${DATABASE_NAME} -c "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${DATABASE_COURSE_USER};"
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Failed to grant table privileges to course database user"
    exit 1
fi
PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d ${DATABASE_NAME} -c "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, UPDATE ON SEQUENCES TO ${DATABASE_COURSE_USER};"
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Failed to grant sequence privileges to course database user"
    exit 1
fi

PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d submitty -c "INSERT INTO courses (term, course, group_name, owner_name, self_registration_type)
VALUES ('${semester}', '${course}', '${ta_www_group}', '${instructor}', ${self_registration_type});"
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Failed to add this course to the master Submitty database."
    echo "HINT:  'insert or update on table \"courses\" violates foreign key constraint...'"
    echo "       may indicate that term ${semester} does not exist in master DB."
    echo "       To fix, try running 'create_term.sh'."
    exit 1
fi

source "${SUBMITTY_INSTALL_DIR}/venv/bin/activate"

python3 "${SUBMITTY_REPOSITORY_DIR}/migration/run_migrator.py" -e course --course "${semester}" "${course}" migrate --initial
if [[ $? -ne "0" ]] ; then
    PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d submitty -c "DELETE FROM courses WHERE term='${semester}' AND course='${course}';"
    echo "ERROR: Failed to create tables within database ${DATABASE_NAME}"
    exit 1
fi

# Everything in the course directory is in place, so give the instructor and the group access to it.
# Don't change anything inside the course directory after this.
#               drwxrws---          instructor     ta_www_group      ./
chown "$instructor:$ta_www_group" "$course_dir"
chmod u=rwx,g=rwxs,o= "$course_dir"

PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d ${DATABASE_NAME} -c "INSERT INTO categories_list (category_desc, rank, visible_date) VALUES ('General Questions', 0, NULL);
INSERT INTO categories_list (category_desc, rank, visible_date) VALUES ('Homework Help', 1, NULL);
INSERT INTO categories_list (category_desc, rank, visible_date) VALUES ('Quizzes', 2, NULL);
INSERT INTO categories_list (category_desc, rank, visible_date) VALUES ('Tests', 3, NULL);"
if [[ "$?" -ne "0" ]] ; then
    echo "ERROR: Failed create default discussion forum categories."
    exit 1
fi

if [[ "$archived" -eq "1" ]] ; then 
    PGPASSWORD=${DATABASE_PASS} psql ${CONN_STRING} -d submitty -c "UPDATE courses SET status=2 WHERE term='${semester}' AND course='${course}';"
    echo "Archived Course ${course}"
fi



echo -e "\nSUCCESS!\n\n"

########################################################################################################################
########################################################################################################################
echo -e "SUCCESS!  new course   $course $semester   CREATED HERE:   $course_dir"
echo -e "SUCCESS!  course page url  ${SUBMISSION_URL}/${semester}/${course}"

########################################################################################################################
########################################################################################################################
