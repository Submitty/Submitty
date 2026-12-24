# -*- mode: ruby -*-
# vi: set ft=ruby :
#
# Provider-specific configuration (VirtualBox, Parallels, VMware, libvirt, QEMU).

def configure_providers(config, host)
  configure_virtualbox(config, host)
  configure_parallels(config, host)
  configure_vmware(config, host)
  configure_libvirt(config, host)
  configure_qemu(config, host)
end

def configure_virtualbox(config, host)
  config.vm.provider 'virtualbox' do |vb, override|
    unless host.custom_box
      if host.base_box || ON_CI
        override.vm.box = BASE_BOXES[:base]
      else
        config.ssh.username = 'root'
        if host.use_prebuilt_version
          override.vm.box_version = ENV.fetch('PREBUILT_VERSION')
        end
      end
    end

    # We limit resources when running on CI to avoid resource exhaustion and it isn't used for grading stuff or
    # other things we do in dev.
    vb.memory = VM_MEMORY
    vb.cpus = VM_CPUS

    # When you put your computer (while running the VM) to sleep, then resume work some time later the VM will be out
    # of sync timewise with the host for however long the host was asleep. Of course, the VM by default will
    # detect this and if the drift is great enough, it'll resync things such that the time matches, otherwise
    # the VM will just slowly adjust the timing so they'll eventually match. However, this can cause confusion when
    # times are important for late day calculations and building so we set the maximum time the VM and host can drift
    # to be 10 seconds at most which should make things work generally ideally
    vb.customize ['guestproperty', 'set', :id, '/VirtualBox/GuestAdd/VBoxService/--timesync-set-threshold', 10000 ]

    # VirtualBox sometimes has isseus with getting the DNS to work inside of itself for whatever reason.
    # While it will sometimes randomly work, we can just set VirtualBox to use a DNS proxy from the host,
    # which seems to be far more reliable in having the DNS work, rather than leaving it to VirtualBox.
    # See https://serverfault.com/a/453260 for more info.
    # vb.customize ["modifyvm", :id, "--natdnsproxy1", "on"]
    vb.customize ["modifyvm", :id, "--natdnshostresolver1", "on"]

    # Sometimes Vagrant will error on trying to SSH into the machine when it starts, due to a bug in how
    # Ubuntu 20.04 and later setup the virtual serial port, where the machine takes minutes to start, plus
    # occasionally restarting. Modifying the behavior of the uart fields, as well as disabling features like USB and
    # audio (which we don't need) seems to greatly reduce boot times and make vagrant work consistently. See
    # https://github.com/hashicorp/vagrant/issues/11777 for more info.
    vb.customize ["modifyvm", :id, "--uart1", "0x3F8", "4"]
    vb.customize ["modifyvm", :id, "--uartmode1", "file", File::NULL]
    vb.customize ["modifyvm", :id, "--audio", "none"]
    vb.customize ["modifyvm", :id, "--usb", "off"]
    vb.customize ["modifyvm", :id, "--uart1", "off"]
    vb.customize ["modifyvm", :id, "--uart2", "off"]
    vb.customize ["modifyvm", :id, "--uart3", "off"]
    vb.customize ["modifyvm", :id, "--uart4", "off"]

    mount_folders(override, ["dmode=775", "fmode=664"])

    if ARGV.include?('ssh')
      override.ssh.timeout = 20
    end
  end
end

def configure_parallels(config, host)
  config.vm.provider "parallels" do |prl, override|
    unless host.custom_box
      if (host.arm || host.apple_silicon)
        override.vm.box = BASE_BOXES[:arm_bento]
      end
    end

    prl.memory = VM_MEMORY
    prl.cpus = VM_CPUS

    mount_folders(override, ["share", "nosuid"])
  end
end

def configure_vmware(config, host)
  config.vm.provider "vmware_desktop" do |vmware, override|
    unless host.custom_box
      if (host.arm || host.apple_silicon)
        override.vm.box = BASE_BOXES[:arm_bento]
      end
    end
    vmware.vmx["memsize"] = VM_MEMORY.to_s
    vmware.vmx["numvcpus"] = VM_CPUS.to_s

    mount_folders(override, [])
  end
end

def configure_libvirt(config, host)
  config.vm.provider "libvirt" do |libvirt, override|
    unless host.custom_box
      override.vm.box = BASE_BOXES[:libvirt]
    end

    libvirt.qemu_use_session = true

    libvirt.memory = VM_MEMORY
    libvirt.cpus = VM_CPUS

    libvirt.forward_ssh_port = true

    mount_folders(override, [], "rsync")
  end
end

def configure_qemu(config, host)
  config.vm.provider "qemu" do |qe, override|
    unless host.custom_box
      if host.apple_silicon
        override.vm.box = BASE_BOXES[:arm_mac_qemu]
      end
    end

    qe.memory = "#{VM_MEMORY}M"
    qe.smp = VM_CPUS
  end
end
