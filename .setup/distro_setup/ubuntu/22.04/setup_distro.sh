#!/usr/bin/env bash

WORKER=0
if [ "$1" == "worker" ]; then
    WORKER=1
fi

# this script must be run by root or sudo
if [[ "$UID" -ne "0" ]] ; then
    echo "ERROR: This script must be run by root or sudo"
    exit
fi

if [ "${DEV_VM}" == 1 ]; then
    export SUBMISSION_URL='http://localhost:1511'
    export SUBMISSION_PORT=1511
    export DATABASE_PORT=16442
    export WEBSOCKET_PORT=8443
fi

#################################################################
# PACKAGE SETUP
#################

# Need to change this otherwise it will hang the script in interactive mode
sed -i "s/#\$nrconf{restart} = 'i';/\$nrconf{restart} = 'a';/" /etc/needrestart/needrestart.conf

# Machines set up before the switch to packages.sury.org (see below) still have the frozen
# ppa:ondrej/php, whose changed label makes apt-get update fail
rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php-*.list
apt-get -qqy update

apt-get install -qqy apt-transport-https ca-certificates curl software-properties-common

# Install PHP from packages.sury.org with its keyring package, see https://packages.sury.org/php/README.txt
# (ppa:ondrej/php is frozen and no longer receives updates). Only add the repository if it isn't
# set up already: a second entry with a different keyring would make apt reject all sources.
# shellcheck disable=SC2016
if ! apt-get indextargets --no-release-info --format '$(REPO_URI)' | grep -q '^https://packages.sury.org/php'; then
    SURY_KEYRING_DIR=$(mktemp -d)
    curl -fsSLo "${SURY_KEYRING_DIR}/debsuryorg-archive-keyring.deb" https://packages.sury.org/debsuryorg-archive-keyring.deb
    dpkg -i "${SURY_KEYRING_DIR}/debsuryorg-archive-keyring.deb"
    rm -rf "${SURY_KEYRING_DIR}"
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list
    # Make it world-readable like other APT sources. Submitty's umask 027 would leave other
    # users unable to read it, so apt run by them (e.g. a monitoring check for updates)
    # would ignore packages.sury.org.
    chmod 644 /etc/apt/sources.list.d/php.list
fi
apt-get -qqy update

apt-get install -qqy python3 python3-dev libpython3.6 python3-pip python3-venv

############################
# NTP: Network Time Protocol
# You want to be sure the clock stays in sync, especially if you have
# deadlines for homework to be submitted.
#
# The default settings are ok, but you can edit /etc/ntp.conf and
# replace the default servers with your local ntp server to reduce
# traffic through your campus uplink (To replace the default servers
# with your own, comment out the default servers by adding a # before
# the lines that begin with “server” and add your server under the
# line that says “Specify one or more NTP servers” with something
# along the lines of “server xxx.xxx.xxx.xxx”)

apt-get install -qqy ntp
service ntp restart

echo "Preparing to install packages.  This may take a while."

apt-get install -qqy libpam-passwdqc

# Set up apache to run with suphp in pre-fork mode since not all
# modules are thread safe (do not combine the commands or you may get
# the worker/threaded mode instead)

apt-get install -qqy ssh sshpass unzip

if [ ${WORKER} == 0 ]; then
    apt-get install -qqy postgresql-14
    apt-get install -qqy apache2 apache2-suexec-custom libapache2-mod-authnz-external libapache2-mod-authz-unixgroup libapache2-mod-wsgi-py3
    apt-get install -qqy php8.3-cli php8.3-fpm php8.3-curl php8.3-pgsql php8.3-zip php8.3-mbstring php8.3-xml php8.3-ds php8.3-imagick php8.3-intl
fi

if [ "${DEV_VM}" == 1 ]; then
    apt-get install -qqy php8.3-xdebug php8.3-ldap php8.3-sqlite3
fi

#Add the scrot screenshotting program
apt-get install -qqy scrot

# Add additional packages for compiling, authentication, and security,
# and program support

# DOCUMENTATION FIXME: Go through this list and categorize purpose of
# these packages (as appropriate.. )

apt-get install -qqy clang autoconf automake autotools-dev diffstat finger gdb \
p7zip-full patchutils libpq-dev unzip valgrind zip libboost-all-dev gcc g++ \
jq libseccomp-dev libseccomp2 seccomp junit flex bison poppler-utils

# HWE kernel headers pull in gcc-12, and clang always selects the newest GCC install it finds,
# so it needs gcc-12's libstdc++ or it can't link C++ (cannot find -lstdc++)
apt-get install -qqy libstdc++-12-dev

apt-get install -qqy ninja-build

if [ ${WORKER} == 0 ]; then
    # NodeJS
    NODE_MAJOR=26
    sudo rm -f /etc/apt/keyrings/nodesource.gpg
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | sudo gpg --batch --dearmor -o /etc/apt/keyrings/nodesource.gpg
    chmod o+r /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_$NODE_MAJOR.x nodistro main" | sudo tee /etc/apt/sources.list.d/nodesource.list
    apt-get update
    apt-get install -y nodejs
fi

#CMAKE
echo "installing cmake"
apt-get install -qqy cmake

# for Lichen (Plagiarism Detection)
#apt-get install -qqy python-clang-6.0

# Install Image Magick for image comparison, etc.
apt-get install -qqy imagemagick

# miscellaneous usability
apt-get install -qqy emacs

curl -fsSL https://download.docker.com/linux/ubuntu/gpg | apt-key add -
apt-key fingerprint 0EBFCD88

add-apt-repository "deb [arch=amd64,arm64] https://download.docker.com/linux/ubuntu $(lsb_release -cs) stable" -y
apt-get update
apt-get install -qqy docker-ce docker-ce-cli
systemctl status docker | head -n 100

apt-get -qqy autoremove

# ------------------------------------------------------------------
# upgrade git to 2.28.0 or greater
# https://git-scm.com/docs/git-init/2.28.0
# need the --initial-branch option
# for creating student submission vcs git repositories
add-apt-repository ppa:git-core/ppa -y
apt-get install git -y
# ------------------------------------------------------------------

# Install OpenLDAP for testing on Vagrant
if [ "${DEV_VM}" == 1 ]; then
    CUR_DIR="$( cd -P "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"

    # shellcheck disable=SC1091
    source "$CUR_DIR/../../../vagrant/setup_ldap.sh"
fi

# Install SAML IdP docker container for testing
if [ "${DEV_VM}" == 1 ]; then
    docker pull submitty/docker-test-saml-idp:latest
fi
