FROM ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive

# =====================================================
# Install base requirements for testing
# =====================================================

# Install system utils
RUN apt-get update \
    && apt-get install -y --no-install-recommends software-properties-common \
    curl \
    git \
    gnupg2 \
    ca-certificates \
    unzip \
    poppler-utils \
    libzbar0 \
    shellcheck \
    yamllint \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install NodeJS
# Node 26 manually installed since it's not avb in default Ubuntu 24.04 packages
RUN apt-get update \
    && curl -fsSL https://deb.nodesource.com/setup_26.x | bash - \
    && apt-get install -y --no-install-recommends nodejs \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install PHP
# PHP 8.3 manually installed from packages.sury.org with its keyring package,
# see https://packages.sury.org/php/README.txt
RUN curl -fsSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb \
    && dpkg -i /tmp/debsuryorg-archive-keyring.deb \
    && rm /tmp/debsuryorg-archive-keyring.deb \
    && echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(. /etc/os-release && echo "$VERSION_CODENAME") main" > /etc/apt/sources.list.d/php.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends php8.3-cli \
    php8.3-xml \
    php8.3-mbstring \
    php8.3-curl \
    php8.3-zip \
    php8.3-ldap \
    php8.3-sqlite3 \
    php8.3-imagick \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install Python
RUN apt-get update \
    && apt-get install -y --no-install-recommends python3 \
    python3-venv \
    python3-pip \
    python3-setuptools \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Set up Submitty global Python venv
ENV VIRTUAL_ENV=/usr/local/submitty/venv
RUN python3 -m venv $VIRTUAL_ENV
ENV PATH="$VIRTUAL_ENV/bin:$PATH"

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# =====================================================
# Set up container directory structure
# =====================================================

ENV HOME=/home/submitty
RUN mkdir -p $HOME/site && chmod 1777 $HOME

# /test_suite needed for python unit tests
RUN mkdir -p /test_suite && chmod 1777 /test_suite
WORKDIR $HOME/site

# =====================================================
# Install testing / linting dependencies
# =====================================================

# Python dependencies
COPY .setup/pip/dev_requirements.txt .setup/pip/system_requirements.txt $HOME/pip/
RUN pip3 install --no-cache-dir \
    -r $HOME/pip/dev_requirements.txt \
    -r $HOME/pip/system_requirements.txt

# Node & PHP dependencies
COPY site/composer.json site/composer.lock site/package.json site/package-lock.json ./
RUN composer install --no-scripts --no-interaction --prefer-dist \
    && npm ci \
    && npm cache clean --force \
    && rm -rf /root/.composer/cache ~/.npm \
    && chmod -R 777 .

# install requirements for python_submitty_utils
COPY python_submitty_utils/requirements.txt $HOME/python_submitty_utils/
RUN pip3 install --no-cache-dir -r $HOME/python_submitty_utils/requirements.txt

# make python_submitty_utils importable
ENV PYTHONPATH="${HOME}/python_submitty_utils"
