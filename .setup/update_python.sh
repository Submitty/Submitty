#!/bin/bash

#################################################################
# PYTHON PACKAGE SETUP
#########################

# print commands as we execute and fail early
set -ev

CONF_DIR="${SUBMITTY_INSTALL_DIR}/config"
WORKER=$([[ $(jq -r '.worker' "${CONF_DIR}"/submitty.json) == "true" ]] && echo 1 || echo 0) || 0
VAGRANT=0

if [ -d "${SUBMITTY_REPOSITORY}/.vagrant" ]; then
    VAGRANT=1
fi

# All users should have access to these files
umask 022

# python3-venv may not be installed on old workers
if ! dpkg -s python3-venv > /dev/null 2>&1; then
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y python3-venv
fi

VENV_PATH="${SUBMITTY_INSTALL_DIR}/venv"

# If the venv is out of date with the python version
# or is partially unbuilt, reinstall the venv
SYSTEM_PYTHON=$(python3 -c 'import sysconfig; print(sysconfig.get_python_version())')

if [[ -d "${VENV_PATH}" ]]; then
    if [[ ! -d "${VENV_PATH}/lib/python${SYSTEM_PYTHON}" ]] || ! "${VENV_PATH}/bin/python3" -m pip --version > /dev/null 2>&1; then
        # leave the venv directory in case the script is running inside it
        cd "${SUBMITTY_INSTALL_DIR}"

        if [[ -d "${VENV_PATH}.old" ]]; then
            # remove the incomplete replacement venv
            rm -rf "${VENV_PATH}"
        else
            mv "${VENV_PATH}" "${VENV_PATH}.old"
        fi

        if python3 -m venv "${VENV_PATH}"; then
            rm -rf "${VENV_PATH}.old"
        else # if creating the venv fails, keep using the old venv
            rm -rf "${VENV_PATH}"
            mv "${VENV_PATH}.old" "${VENV_PATH}"
            exit 1
        fi
    fi
else # if the venv does not exist, just create it
    python3 -m venv "${VENV_PATH}"
    rm -rf "${VENV_PATH}.old"
fi

# shellcheck disable=SC1091
source "${VENV_PATH}/bin/activate"

pip3 install -r "${SUBMITTY_REPOSITORY}"/.setup/pip/system_requirements.txt

if [ ${VAGRANT} == 1 ] && [ "${WORKER}" == 0 ] ; then
    pip3 install -r "${SUBMITTY_REPOSITORY}"/.setup/pip/vagrant_requirements.txt -r "${SUBMITTY_REPOSITORY}"/.setup/pip/dev_requirements.txt
fi
