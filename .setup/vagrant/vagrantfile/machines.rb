# -*- mode: ruby -*-
# vi: set ft=ruby :
#
# Machine definitions: the primary development VM, or the worker VMs when
# WORKER_MODE=1 (see vagrant-workers/workers.py).

def get_workers()
  worker_file = File.join(SUBMITTY_ROOT, '.vagrant', 'workers.json')
  if File.file?(worker_file)
    return JSON.parse(File.read(worker_file), symbolize_names: true)[:workers]
  else
    return Hash[]
  end
end

# Hands `vagrant workers ...` off to the workers script. Does not return.
def run_workers_command(host)
  if host.apple_silicon
    exec("arch", "-arm64", "python3", "vagrant-workers/workers.py", *ARGV[1..])
  end
  exec("python3", "vagrant-workers/workers.py", *ARGV[1..])
end

# Specify the various machines that we might develop on. After defining a name, we
# can specify if the vm is our "primary" one (if we don't specify a VM, it'll use
# that one) as well as making sure all non-primary ones have "autostart: false" set
# so that when we do "vagrant up", it doesn't spin up those machines.
def define_machines(config, host)
  if ENV.fetch('WORKER_MODE', '0') == '1'
    define_worker_machines(config)
  else
    define_primary_machine(config, host)
  end
end

def define_worker_machines(config)
  get_workers.map do |worker_name, data|
    config.vm.define worker_name do |ubuntu|
      ubuntu.vm.network 'private_network', ip: data[:ip_addr]
      ubuntu.vm.network 'forwarded_port', guest: 22, host: data[:ssh_port], id: 'ssh' unless data[:ssh_port].nil?
      ubuntu.vm.provision 'shell', inline: gen_script(worker_name, worker: true, base: true)

      ubuntu.vm.provider "qemu" do |qe, override|
        qe.ssh_host = data[:ip_addr]
        qe.ssh_port = 22
        qe.socket_fd = 3
        qe.mac_address = data[:mac_addr]
        mount_folders(override, [], 'smb', ENV.fetch('GATEWAY_IP', '10.0.2.2'))
      end
    end
  end
end

def define_primary_machine(config, host)
  vm_name = 'ubuntu-22.04'
  config.vm.define vm_name, primary: true do |ubuntu|
    ubuntu.vm.network 'forwarded_port', guest: 1511, host: ENV.fetch('VM_PORT_SITE', 1511)
    ubuntu.vm.network 'forwarded_port', guest: 8443, host: ENV.fetch('VM_PORT_WS',   8443)
    ubuntu.vm.network 'forwarded_port', guest: 5432, host: ENV.fetch('VM_PORT_DB',  16442)
    ubuntu.vm.network 'forwarded_port', guest: 7000, host: ENV.fetch('VM_PORT_SAML', 7001)
    ubuntu.vm.network 'forwarded_port', guest:   22, host: ENV.fetch('VM_PORT_SSH',  2222), id: 'ssh'
    ubuntu.vm.provision 'shell', inline: gen_script(vm_name, base: host.base_box)

    ubuntu.vm.provider "qemu" do |qe, override|
      qe.ssh_port = ENV.fetch('VM_PORT_SSH', 2222)
      mount_folders(override, [], 'smb')
    end
  end
end
