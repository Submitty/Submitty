# -*- mode: ruby -*-
# vi: set ft=ruby :

# Usage:
#   vagrant up
#       or
#   NO_SUBMISSIONS=1 vagrant up
#       or
#   EXTRA=rpi vagrant up
#       or
#   VM_MEMORY=4096 VM_CPUS=4 vagrant up
#
#
# If you want to override the default image used for the virtual machines, you can set the
# environment variable VAGRANT_BOX. See https://vagrantup.com/boxes/search for a list of
# distributed boxes. For example:
#
# VAGRANT_BOX=ubuntu/focal64 vagrant up
#
#
# If you want to install extra packages (such as rpi or matlab), you need to have the environment
# variable EXTRA set. The easiest way to do this is doing:
#
# EXTRA=rpi vagrant up
#   or
# EXTRA=rpi,matlab vagrant up
#
# If you don't want any submissions to be automatically generated for the courses created
# by vagrant, you'll want to specify NO_SUBMISSIONS flag.
#
# You can also customize VM resources using environment variables:
# VM_MEMORY=4096 VM_CPUS=4 vagrant up
#
#
# The configuration is split across the files in .setup/vagrant/vagrantfile/:
#   settings.rb       - CI detection, VM resources, base boxes, host platform detection
#   provisioning.rb   - the shell script that installs Submitty inside the VM
#   synced_folders.rb - shared folders for the Submitty repo and optional sibling repos
#   machines.rb       - the primary VM and worker VM definitions
#   providers.rb      - VirtualBox, Parallels, VMware, libvirt and QEMU settings

# Don't buffer output.
$stdout.sync = true
$stderr.sync = true

%w(settings provisioning synced_folders machines providers).each do |file|
  require_relative ".setup/vagrant/vagrantfile/#{file}"
end

Vagrant.configure(2) do |config|
  if Vagrant.has_plugin?('vagrant-env')
    config.env.enable
  end

  # Warn the user if they attempt to re-provision
  if ARGV[0] == 'provision' and not Dir.glob(".vagrant/machines/*/*/action_provision").empty?
    print "\e[31mWarning: A virtual machine has already been provisioned. Re-provisioning may destroy this existing virtual machine state.\nAre you sure you would like to proceed?\e[0m [y/N] "
    if STDIN.gets.chomp.downcase != 'y'
      exit
    end
  end

  config.ssh.insert_key = !ON_CI

  config.vm.box = ENV.fetch('VAGRANT_BOX', BASE_BOXES.default)

  # Must come after config.env.enable so that values from a .env file are picked up.
  host = detect_host

  # The time in seconds that Vagrant will wait for the machine to boot and be accessible.
  config.vm.boot_timeout = 600

  if ARGV[0] == 'workers'
    run_workers_command(host)
  end

  define_machines(config, host)
  configure_providers(config, host)

  config.vm.provision :shell, :inline => " sudo timedatectl set-timezone America/New_York", run: "once"

  # to use the command below, first install the vagrant plugin:
  #
  #   vagrant plugin install vagrant-timezone
  #
  if Vagrant.has_plugin?("vagrant-timezone")
    config.timezone.value = "America/New_York"
  end

  if ARGV.include?('ssh')
    config.ssh.username = 'root'
    config.ssh.password = 'vagrant'
  end
end
